<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The receipt types besides a normal sale: pro forma (from a quote), training, and the copy that replaces an original
 * once it has been handed out. Part of FiscalisationService (same locks, queue and request records).
 *
 * Sources: 'sales_order' (copy_no numbers each pro forma sale, its refund shares the number) and 'training'.
 */
trait FiscalModes
{
    /* ---------------------------------------------------------------- pro forma */

    private function order(int $tenantId, int $orderId): ?array
    {
        $s = $this->conn->prepare('SELECT o.*, p.tin AS party_tin FROM sales_order_list o LEFT JOIN party_list p ON p.id = o.party_id AND p.tenant_id = o.tenant_id WHERE o.id = ? AND o.tenant_id = ?');
        $s->bind_param('ii', $orderId, $tenantId);
        $s->execute();
        return $s->get_result()->fetch_assoc() ?: null;
    }

    /** Why no new pro forma sale can be issued for this order, or null. */
    public function proformaProblem(array $order): ?string
    {
        if (in_array($order['status'], ['converted_to_invoice', 'cancelled', 'declined', 'superseded'], true)) {
            return 'A pro forma cannot be issued for a ' . str_replace('_', ' ', (string)$order['status']) . ' order.';
        }
        if ($order['status'] !== 'confirmed' && QuotationService::isExpired($order['valid_until'] ?? null, date('Y-m-d'))) {
            return 'This quote has expired. Extend its validity or revise it first.';
        }
        return null;
    }

    /** The latest pro forma sale of an order and, if it has one, its refund. @return array{0:?array,1:?array} */
    public function proforma(int $tenantId, int $orderId): array
    {
        $sale = $refund = null;
        $docs = array_filter($this->documents($tenantId, 'sales_order', $orderId), static fn (array $d): bool => $d['invoice_type'] === 'proforma' && $d['status'] !== 'void');
        foreach ($docs as $d) {
            if ($d['transaction_type'] === 'sale' && (!$sale || (int)$d['copy_no'] > (int)$sale['copy_no'])) {
                $sale = $d;
            }
        }
        foreach ($docs as $d) {
            if ($sale && $d['transaction_type'] === 'refund' && (int)$d['copy_no'] === (int)$sale['copy_no']) {
                $refund = $d;
            }
        }
        return [$sale, $refund];
    }

    /**
     * Sign a pro forma sale for a quote. An open one (signed and not refunded) is returned as it is: a second one is
     * only issued after the first has been refunded. Null when signing is off or the order is not this company's.
     * A string says why it is refused.
     */
    public function signProforma(int $tenantId, int $orderId): array|string|null
    {
        if (!$this->enabled($tenantId) || !($order = $this->order($tenantId, $orderId))) {
            return null;
        }
        [$sale, $refund] = $this->proforma($tenantId, $orderId);
        if ($sale && $sale['status'] !== 'signed') {
            return $this->retry($tenantId, (int)$sale['id']);
        }
        if ($sale && !$refund) {
            return $sale;
        }
        if ($refund && $refund['status'] !== 'signed') {
            return 'Finish the refund of the last pro forma first.';
        }
        if ($why = $this->proformaProblem($order)) {
            return $why;
        }
        $n = 0;
        foreach ($this->documents($tenantId, 'sales_order', $orderId) as $d) {
            $n = max($n, (int)$d['copy_no'] + 1);
        }
        return $this->sign($tenantId, 'sales_order', $orderId, 'proforma', 'sale', $n, fn () => $this->proformaRequest($tenantId, $order));
    }

    /** Sign the refund of the order's open pro forma. Null when there is nothing to refund. */
    public function refundProforma(int $tenantId, int $orderId): ?array
    {
        [$sale, $refund] = $this->proforma($tenantId, $orderId);
        if ($refund) {
            return $refund['status'] === 'signed' ? $refund : $this->retry($tenantId, (int)$refund['id']);
        }
        if (!$sale || $sale['status'] !== 'signed' || !$this->enabled($tenantId)) {
            return null;
        }
        return $this->sign($tenantId, 'sales_order', $orderId, 'proforma', 'refund', (int)$sale['copy_no'], fn () => $this->mirror($sale, 'proforma', 'refund'));
    }

    private function proformaRequest(int $tenantId, array $order): array|string
    {
        $body = $this->base($tenantId, (string)$order['order_no'], $order['party_tin'] ?? '');
        if (is_string($body)) {
            return $body;
        }
        $q = $this->conn->query('SELECT i.item_name, i.qty, i.tax_rate, i.tax_label, i.amount, p.barcode FROM sales_order_items i
            LEFT JOIN product_list p ON p.id = i.product_id AND p.tenant_id = ' . $tenantId . ' WHERE i.sales_order_id = ' . (int)$order['id'] . ' ORDER BY i.id');
        $untaxed = (float)$order['tax_amount'] == 0.0;
        $lines = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $r) {
            $lines[] = ['name' => (string)$r['item_name'], 'qty' => (float)$r['qty'], 'gross' => (float)$r['amount'], 'rate' => $untaxed ? 0.0 : (float)$r['tax_rate'], 'label' => (string)$r['tax_label'], 'gtin' => (string)($r['barcode'] ?? '')];
        }
        $total = (float)$order['total'];
        if ($lines && abs(array_sum(array_column($lines, 'gross')) - (float)$order['discount'] - $total) > max(0.02, 0.006 * count($lines))) {
            return 'The order total does not match its lines, so it cannot be signed.';
        }
        $items = $this->items($tenantId, $lines, $total);
        if (is_string($items)) {
            return $items;
        }
        $body['invoiceType'] = self::INVOICE_TYPES['proforma'];
        return $body + ['payment' => [['amount' => round($total, 2), 'paymentType' => self::PAYMENT_TYPES['other']]], 'items' => $items];
    }

    /** The signed, unrefunded pro forma an invoice was raised from (any version of the quote), for the reference fields. */
    private function proformaFor(int $tenantId, array $inv): ?array
    {
        $from = (int)($inv['source_order_id'] ?? 0);
        $q = $this->conn->query("SELECT o.id FROM sales_order_list o WHERE o.tenant_id = {$tenantId} AND (o.invoice_id = " . (int)$inv['id'] . " OR o.id = {$from}
            OR COALESCE(o.quote_root_id, o.id) IN (SELECT COALESCE(x.quote_root_id, x.id) FROM sales_order_list x WHERE x.tenant_id = {$tenantId} AND (x.id = {$from} OR x.invoice_id = " . (int)$inv['id'] . ')))');
        $found = null;
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $o) {
            [$sale, $refund] = $this->proforma($tenantId, (int)$o['id']);
            if ($sale && !$refund && $sale['status'] === 'signed' && (!$found || (int)$sale['id'] > (int)$found['id'])) {
                $found = $sale;
            }
        }
        return $found;
    }

    /** A pro forma that never reached FRCS is set aside once its quote is closed or gone. Null when it still applies. */
    private function abandonProforma(int $tenantId, array $d): ?array
    {
        if ($d['invoice_type'] !== 'proforma' || $d['transaction_type'] !== 'sale' || $d['status'] !== 'failed') {
            return null;
        }
        $order = $this->order($tenantId, (int)$d['source_id']);
        if ($order && !$this->proformaProblem($order)) {
            return null;
        }
        $this->conn->query("UPDATE fiscal_documents SET status = 'void' WHERE id = " . (int)$d['id'] . ' AND tenant_id = ' . $tenantId);
        return $this->byId((int)$d['id']);
    }

    /* ---------------------------------------------------------------- training */

    /**
     * Save and sign a practice sale. Nothing but training_sales and its fiscal record is written.
     *
     * @param list<array{name:string,qty:float,price:float,label:string,gtin?:string}> $lines prices include tax
     * @return array|string the fiscal record, or why the sale was refused
     */
    public function signTraining(int $tenantId, string $token, array $lines, string $buyerTin, string $paymentType): array|string
    {
        if (!$this->enabled($tenantId)) {
            return 'Fiscal signing is switched off for this company.';
        }
        if (!preg_match('/^[a-f0-9]{32}$/D', $token)) {
            return 'This page has expired. Reload it and try again.';
        }
        if (!$lines || count($lines) > 100) {
            return 'Enter between 1 and 100 lines.';
        }
        $rates = $this->taxRates($tenantId);
        if (!$rates) {
            $why = $this->refreshTaxRates($tenantId);
            $rates = $this->taxRates($tenantId);
            if (!$rates) {
                return 'The FRCS tax labels could not be read: ' . $why;
            }
        }
        $clean = [];
        $total = 0.0;
        foreach ($lines as $l) {
            $name = trim((string)($l['name']));
            $qty = round((float)($l['qty']), 3);
            $price = round((float)($l['price']), 2);
            $label = (string)($l['label']);
            if ($name === '' || $qty < 0.001 || $qty > 1000000 || $price < 0 || $price > 10000000 || !isset($rates[$label])) {
                return 'Each line needs a name, a quantity, a price and a tax label.';
            }
            $gross = round($qty * $price, 2);
            $total += $gross;
            $clean[] = ['name' => mb_substr($name, 0, 250), 'qty' => $qty, 'gross' => $gross, 'rate' => (float)$rates[$label]['rate'], 'label' => $label, 'gtin' => trim((string)($l['gtin'] ?? ''))];
        }
        $total = round($total, 2);
        $tin = trim($buyerTin);
        if (mb_strlen($tin) > 20 || !isset(self::PAYMENT_TYPES[$paymentType])) {
            return 'Check the buyer TIN (20 characters at most) and the payment type.';
        }
        $json = (string)json_encode($clean, JSON_UNESCAPED_UNICODE);
        $uid = $this->userId ?: null;
        // The same form sent twice finds the first sale again.
        $s = $this->conn->prepare('INSERT INTO training_sales (tenant_id, token, lines_json, total, buyer_tin, payment_type, created_by) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
        $s->bind_param('issdssi', $tenantId, $token, $json, $total, $tin, $paymentType, $uid);
        if (!$s->execute() || !($id = (int)$this->conn->insert_id)) {
            return 'The training sale could not be saved.';
        }
        // A form corrected and sent again must not sign what it held the first time.
        $kept = $this->conn->query('SELECT lines_json, total, buyer_tin, payment_type FROM training_sales WHERE id = ' . $id)->fetch_assoc();
        if (json_decode((string)$kept['lines_json'], true) != $clean || (float)$kept['total'] !== $total || $kept['buyer_tin'] !== $tin || $kept['payment_type'] !== $paymentType) {
            return 'This page has already sent a training sale with different details. Reload it and enter the sale again.';
        }
        return $this->sign($tenantId, 'training', $id, 'training', 'sale', 0, fn () => $this->trainingRequest($tenantId, $id)) ?? 'The training sale could not be signed.';
    }

    public function refundTraining(int $tenantId, int $id): ?array
    {
        $sale = $this->find($tenantId, 'training', $id, 'training', 'sale');
        $refund = $this->find($tenantId, 'training', $id, 'training', 'refund');
        if ($refund) {
            return $refund['status'] === 'signed' ? $refund : $this->retry($tenantId, (int)$refund['id']);
        }
        if (!$sale || $sale['status'] !== 'signed' || !$this->enabled($tenantId)) {
            return null;
        }
        return $this->sign($tenantId, 'training', $id, 'training', 'refund', 0, fn () => $this->mirror($sale, 'training', 'refund'));
    }

    private function trainingRequest(int $tenantId, int $id): array|string
    {
        $q = $this->conn->query('SELECT * FROM training_sales WHERE id = ' . $id . ' AND tenant_id = ' . $tenantId);
        $t = $q ? $q->fetch_assoc() : null;
        if (!$t) {
            return 'This training sale was not found.';
        }
        $body = $this->base($tenantId, 'TRAINING-' . $id, $t['buyer_tin']);
        if (is_string($body)) {
            return $body;
        }
        $items = $this->items($tenantId, (array)json_decode((string)$t['lines_json'], true), (float)$t['total']);
        if (is_string($items)) {
            return $items;
        }
        $body['invoiceType'] = self::INVOICE_TYPES['training'];
        return $body + ['payment' => [['amount' => round((float)$t['total'], 2), 'paymentType' => self::PAYMENT_TYPES[$t['payment_type']] ?? 0]], 'items' => $items];
    }

    /** Rebuild an unsigned pro forma or training request. */
    private function modeRequest(int $tenantId, array $d): array|string
    {
        $type = (string)$d['source_type'];
        $id = (int)$d['source_id'];
        if ($d['transaction_type'] === 'refund') {
            $sale = $this->find($tenantId, $type, $id, $d['invoice_type'], 'sale', (int)$d['copy_no']);
            return $sale && $sale['status'] === 'signed' ? $this->mirror($sale, $d['invoice_type'], 'refund') : 'The original has not been signed.';
        }
        if ($type === 'training') {
            return $this->trainingRequest($tenantId, $id);
        }
        $order = $this->order($tenantId, $id);
        return $order && !$this->proformaProblem($order) ? $this->proformaRequest($tenantId, $order) : 'This quote is no longer open.';
    }

    /* ---------------------------------------------------------------- originals and copies */

    /** Take the one chance to hand out the original. True for exactly one caller. */
    private function claimOriginal(int $tenantId, int $documentId): bool
    {
        $this->conn->query("UPDATE fiscal_documents SET issued_at = NOW() WHERE id = {$documentId} AND tenant_id = {$tenantId} AND issued_at IS NULL");
        return $this->conn->affected_rows === 1;
    }

    /** The original was not handed out after all (the email did not send, the file could not be built). @param list<int> $documentIds */
    public function releaseOriginals(int $tenantId, array $documentIds): void
    {
        if ($documentIds) {
            $this->conn->query('UPDATE fiscal_documents SET issued_at = NULL WHERE tenant_id = ' . $tenantId . ' AND id IN (' . implode(',', array_map('intval', $documentIds)) . ')');
        }
    }

    /**
     * What may be printed for one signed normal document: the original the first time, then its signed copy. One copy
     * is signed and then used again for every later print, so reloading a page or a customer downloading again never
     * sends anything more to FRCS. A copy that could not be signed is retried no sooner than the queue would.
     *
     * @return array{doc:?array,claimed:bool} doc null: no copy could be signed yet, so nothing may be printed
     */
    public function printable(int $tenantId, array $orig): array
    {
        if ($this->claimOriginal($tenantId, (int)$orig['id'])) {
            return ['doc' => $orig, 'claimed' => true];
        }
        // With signing switched off no copy can be signed: the same receipt is shown, marked as a copy.
        if (!$this->enabled($tenantId)) {
            return ['doc' => ['invoice_type' => 'copy'] + $orig, 'claimed' => false];
        }
        $type = (string)$orig['source_type'];
        $id = (int)$orig['source_id'];
        $signed = $waiting = null;
        $n = 0;
        foreach ($this->documents($tenantId, $type, $id) as $d) {
            if ($d['invoice_type'] !== 'copy') {
                continue;
            }
            $n = max($n, (int)$d['copy_no']);
            if ($d['transaction_type'] !== $orig['transaction_type'] || $d['status'] === 'void') {
                continue;
            }
            $d['status'] === 'signed' ? $signed = $d : $waiting = $d;
        }
        if (!$signed && $waiting) {
            $later = $this->conn->query('SELECT 1 FROM fiscal_documents WHERE id = ' . (int)$waiting['id'] . ' AND next_retry_at > NOW()');
            $signed = $later && $later->num_rows ? null : $this->retry($tenantId, (int)$waiting['id']);
        } elseif (!$signed) {
            $signed = $this->sign($tenantId, $type, $id, 'copy', (string)$orig['transaction_type'], $n + 1, fn () => $this->mirror($orig, 'copy', (string)$orig['transaction_type']));
        }
        return ['doc' => ($signed['status'] ?? '') === 'signed' ? $signed : null, 'claimed' => false];
    }

    /**
     * The fiscal receipts to print with an invoice: each signed sale and refund, as printable() gives it.
     * A downloaded or emailed file ($electronic) is the original every time and sends nothing to FRCS.
     *
     * @return array{docs:list<array<string,mixed>>,claimed:list<int>,problem:?string}
     */
    public function printSet(int $tenantId, int $invoiceId, bool $electronic = false): array
    {
        $docs = $claimed = [];
        foreach ($this->signedForInvoice($tenantId, $invoiceId) as $d) {
            if ($d['invoice_type'] !== 'normal') {
                continue;
            }
            $p = $electronic
                ? ['doc' => $d, 'claimed' => $this->claimOriginal($tenantId, (int)$d['id'])]
                : $this->printable($tenantId, $d);
            if ($p['claimed']) {
                $claimed[] = (int)$d['id'];
            }
            if (!$p['doc']) {
                $this->releaseOriginals($tenantId, $claimed);
                return ['docs' => [], 'claimed' => [], 'problem' => 'The original has already been issued, and FRCS has not signed the copy yet. Try again shortly.'];
            }
            $docs[] = $p['doc'];
        }
        return ['docs' => $docs, 'claimed' => $claimed, 'problem' => null];
    }
}
