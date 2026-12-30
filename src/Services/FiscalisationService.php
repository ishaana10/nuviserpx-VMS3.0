<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Features;
use mysqli;

/**
 * Signs invoices and credit notes with FRCS and keeps the record of each attempt.
 *
 * A document is 'signed' (FRCS returned a fiscal number), 'failed' (certainly not signed) or 'pending' (sent, no
 * usable answer: FRCS may have signed it). A pending document is looked up by its RequestId before anything is sent
 * again. The request is stored before it leaves, and signing never runs inside an accounting transaction.
 */
final class FiscalisationService
{
    private const INVOICE_TYPES = ['normal' => 0, 'proforma' => 1, 'copy' => 2, 'training' => 3, 'advance' => 4];
    private const TRANSACTION_TYPES = ['sale' => 0, 'refund' => 1];
    public const PAYMENT_TYPES = ['other' => 0, 'cash' => 1, 'card' => 2, 'check' => 3, 'wire' => 4, 'voucher' => 5, 'mobile' => 6];
    /** Reference used for an original that was raised before fiscal signing. */
    private const PRE_FISCAL_REF = 'XXXXXXXX-XXXXXXXX-1';

    /** Test hook: replaces the network. */
    public static $transport = null;

    private bool $ratesTried = false;

    public function __construct(private readonly mysqli $conn, private readonly int $userId = 0, private readonly string $cashier = '') {}

    public function enabled(int $tenantId): bool
    {
        if (!Features::vms()) {
            return false;
        }
        $s = (new VmsSettingsService($this->conn))->get($tenantId);
        return $s !== null && (int)$s['enabled'] === 1;
    }

    /* ---------------------------------------------------------------- reading */

    /** @return list<array<string,mixed>> */
    public function documents(int $tenantId, string $sourceType, int $sourceId): array
    {
        $s = $this->conn->prepare('SELECT * FROM fiscal_documents WHERE tenant_id = ? AND source_type = ? AND source_id = ? ORDER BY id');
        if (!$s) {
            return [];
        }
        $s->bind_param('isi', $tenantId, $sourceType, $sourceId);
        $s->execute();
        return $s->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    private function find(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo = 0): ?array
    {
        foreach ($this->documents($tenantId, $type, $id) as $d) {
            if ($d['invoice_type'] === $invoiceType && $d['transaction_type'] === $txType && (int)$d['copy_no'] === $copyNo) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Why the document can no longer be changed or removed, or null. Holds even when signing has since been
     * switched off: what FRCS has signed stays signed.
     */
    public function lockProblem(int $tenantId, string $sourceType, int $sourceId): ?string
    {
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            if ($d['status'] === 'signed') {
                return 'This has been signed by FRCS, so it cannot be changed or deleted. Cancel it or raise a credit note instead.';
            }
            if ($d['status'] === 'pending') {
                return 'FRCS may already have signed this. Retry fiscal signing first to find out.';
            }
        }
        return null;
    }

    /** Set aside records of a cancelled or removed document that FRCS certainly never signed. */
    public function voidUnsigned(int $tenantId, string $sourceType, int $sourceId): void
    {
        $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'void' WHERE tenant_id = ? AND source_type = ? AND source_id = ? AND status = 'failed' AND transaction_type = IF(source_type = 'invoice', 'sale', 'refund')");
        if ($s) {
            $s->bind_param('isi', $tenantId, $sourceType, $sourceId);
            $s->execute();
        }
    }

    /** Why the document may not be printed or emailed yet, or null. */
    public function outputProblem(int $tenantId, string $sourceType, int $sourceId): ?string
    {
        $enabled = $this->enabled($tenantId);
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            // A company that has switched signing off is not held back by documents FRCS never signed.
            if (($d['status'] === 'pending' || ($d['status'] === 'failed' && $enabled)) && $d['invoice_type'] === 'normal') {
                return 'This is waiting for FRCS to sign it, so it cannot be printed or emailed yet.';
            }
        }
        // An issued invoice with no signature at all (API payment, an interrupted save) is held too.
        if (!$enabled || $sourceType !== 'invoice' || !($inv = $this->invoice($tenantId, $sourceId))) {
            return null;
        }
        if ($inv['status'] === 'draft') {
            return 'A draft is not a fiscal invoice. Issue it before printing or emailing.';
        }
        $orig = $this->find($tenantId, 'invoice', $sourceId, 'normal', 'sale');
        if ($inv['status'] === 'cancelled' || ($orig && $orig['status'] === 'signed') || $this->beforeGoLive($tenantId, $inv)) {
            return null;
        }
        return 'This is waiting for FRCS to sign it, so it cannot be printed or emailed yet.';
    }

    /** Raised before signing was switched on: it was never a fiscal invoice and is not signed later. */
    private function beforeGoLive(int $tenantId, array $inv): bool
    {
        $at = (string)((new VmsSettingsService($this->conn))->get($tenantId)['enabled_at'] ?? '');
        return $at !== '' && (string)($inv['date_created'] ?? '') < $at;
    }

    /* ---------------------------------------------------------------- signing */

    /** Sign an issued invoice (a normal sale). Returns the fiscal record, or null when there is nothing to sign. */
    public function signInvoice(int $tenantId, int $invoiceId, bool $issuing = false): ?array
    {
        $existing = $this->find($tenantId, 'invoice', $invoiceId, 'normal', 'sale');
        if ($existing && $existing['status'] === 'signed') {
            return $existing;
        }
        if (!$this->enabled($tenantId)) {
            return null;
        }
        $inv = $this->invoice($tenantId, $invoiceId);
        if (!$inv || in_array($inv['status'], ['draft', 'cancelled'], true) || (!$existing && !$issuing && $this->beforeGoLive($tenantId, $inv))) {
            return null;
        }
        return $this->sign($tenantId, 'invoice', $invoiceId, 'normal', 'sale', 0, fn () => $this->invoiceRequest($tenantId, $inv));
    }

    /** The fiscal refund for a cancelled invoice. Null when the invoice was never signed. */
    public function refundInvoice(int $tenantId, int $invoiceId): ?array
    {
        $orig = $this->find($tenantId, 'invoice', $invoiceId, 'normal', 'sale');
        if (!$orig || $orig['status'] !== 'signed') {
            return null;
        }
        return $this->sign($tenantId, 'invoice', $invoiceId, 'normal', 'refund', 0, fn () => $this->mirror($orig, 'normal', 'refund'));
    }

    /**
     * A fiscal copy of a signed sale or refund (a reprint given as a new document).
     */
    public function copy(int $tenantId, string $sourceType, int $sourceId): ?array
    {
        $orig = null;
        $copies = 0;
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            if ($d['invoice_type'] === 'normal' && $d['status'] === 'signed') {
                $orig = $d;
            }
            if ($d['invoice_type'] === 'copy') {
                $copies = max($copies, (int)$d['copy_no']);
                if ($d['status'] !== 'signed' && $d['status'] !== 'void') {
                    return $this->retry($tenantId, (int)$d['id']);
                }
            }
        }
        if (!$orig || !$this->enabled($tenantId)) {
            return null;
        }
        return $this->sign($tenantId, $sourceType, $sourceId, 'copy', $orig['transaction_type'], $copies + 1, fn () => $this->mirror($orig, 'copy', $orig['transaction_type']));
    }

    /** The fiscal refund for a customer credit note. */
    public function signCreditNote(int $tenantId, int $noteId): ?array
    {
        $existing = $this->find($tenantId, 'credit_note', $noteId, 'normal', 'refund');
        if ($existing && $existing['status'] === 'signed') {
            return $existing;
        }
        if (!$this->enabled($tenantId)) {
            $q = $this->conn->query('SELECT document_id FROM credit_notes WHERE id = ' . $noteId . ' AND tenant_id = ' . $tenantId . " AND note_type = 'credit' AND status = 'issued'");
            $sold = $this->find($tenantId, 'invoice', (int)($q ? ($q->fetch_row()[0] ?? 0) : 0), 'normal', 'sale');
            if (!$sold || $sold['status'] !== 'signed') {
                return null;
            }
            $doc = $existing ?: $this->open($tenantId, 'credit_note', $noteId, 'normal', 'refund', 0);
            return $doc ? $this->record((int)$doc['id'], 'failed', 'Fiscal signing was off when this credit note was raised.') : null;
        }
        $s = $this->conn->prepare("SELECT * FROM credit_notes WHERE id = ? AND tenant_id = ? AND note_type = 'credit' AND status = 'issued'");
        $s->bind_param('ii', $noteId, $tenantId);
        $s->execute();
        $note = $s->get_result()->fetch_assoc();
        if (!$note) {
            return null;
        }
        return $this->sign($tenantId, 'credit_note', $noteId, 'normal', 'refund', 0, fn () => $this->creditNoteRequest($tenantId, $note));
    }

    /** Try an unsigned record again. */
    public function retry(int $tenantId, int $documentId): ?array
    {
        $s = $this->conn->prepare('SELECT * FROM fiscal_documents WHERE id = ? AND tenant_id = ?');
        $s->bind_param('ii', $documentId, $tenantId);
        $s->execute();
        $d = $s->get_result()->fetch_assoc();
        if (!$d || in_array($d['status'], ['signed', 'void'], true) || ($d['status'] !== 'pending' && !$this->enabled($tenantId))) {
            return $d ?: null;
        }
        $id = (int)$d['source_id'];
        $build = function () use ($tenantId, $d, $id) {
            if ($d['invoice_type'] === 'normal' && $d['source_type'] === 'invoice' && $d['transaction_type'] === 'sale') {
                $inv = $this->invoice($tenantId, $id);
                return $inv && !in_array($inv['status'], ['draft', 'cancelled'], true) ? $this->invoiceRequest($tenantId, $inv) : 'This invoice is no longer issued.';
            }
            if ($d['source_type'] === 'credit_note' && $d['invoice_type'] === 'normal') {
                $q = $this->conn->query('SELECT * FROM credit_notes WHERE id = ' . $id . ' AND tenant_id = ' . $tenantId . " AND status = 'issued'");
                $note = $q ? $q->fetch_assoc() : null;
                return $note ? $this->creditNoteRequest($tenantId, $note) : 'This credit note is no longer issued.';
            }
            // Refunds of cancellations and copies repeat what was signed before.
            $orig = null;
            foreach ($this->documents($tenantId, $d['source_type'], $id) as $o) {
                if ($o['invoice_type'] === 'normal' && $o['status'] === 'signed') {
                    $orig = $o;
                }
            }
            return $orig ? $this->mirror($orig, $d['invoice_type'], $d['transaction_type']) : 'The original has not been signed.';
        };
        return $this->sign($tenantId, $d['source_type'], $id, $d['invoice_type'], $d['transaction_type'], (int)$d['copy_no'], $build);
    }

    /** Retry everything unsigned for a company. @return array{signed:int,left:int} */
    public function retryPending(int $tenantId, int $limit = 50): array
    {
        $out = ['signed' => 0, 'left' => 0];
        if (!$this->enabled($tenantId)) {
            return $out;
        }
        $q = $this->conn->query('SELECT id FROM fiscal_documents WHERE tenant_id = ' . $tenantId . " AND status IN ('failed','pending') ORDER BY last_tried_at, id LIMIT " . $limit);
        $retry = $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
        // Issued invoices that never got as far as a record.
        $s = $this->conn->prepare("SELECT i.id FROM invoice_list i JOIN vms_settings v ON v.tenant_id = i.tenant_id
            WHERE i.tenant_id = ? AND i.status NOT IN ('draft','cancelled') AND i.date_created >= v.enabled_at
              AND NOT EXISTS (SELECT 1 FROM fiscal_documents f WHERE f.tenant_id = i.tenant_id AND f.source_type = 'invoice' AND f.source_id = i.id)
            ORDER BY i.id LIMIT ?");
        $s->bind_param('ii', $tenantId, $limit);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $d = $this->signInvoice($tenantId, (int)$r['id']);
            $out[($d['status'] ?? '') === 'signed' ? 'signed' : 'left']++;
        }
        foreach ($retry as $r) {
            $d = $this->retry($tenantId, (int)$r['id']);
            $out[($d['status'] ?? '') === 'signed' ? 'signed' : 'left']++;
        }
        return $out;
    }

    /**
     * @param callable():(array|string) $build the request body, or why it cannot be built
     */
    private function sign(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo, callable $build): ?array
    {
        $lock = $this->conn->real_escape_string("fiscal:{$tenantId}:{$type}:{$id}");
        $got = $this->conn->query("SELECT GET_LOCK('{$lock}', 45)");
        if (!$got || (int)$got->fetch_row()[0] !== 1) {
            return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
        }
        try {
            $this->ratesTried = false;
            $doc = $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo)
                ?? $this->open($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
            if (!$doc || in_array($doc['status'], ['signed', 'void'], true)) {
                return $doc;
            }
            $docId = (int)$doc['id'];
            $this->conn->query('UPDATE fiscal_documents SET last_tried_at = NOW() WHERE id = ' . $docId);
            $env = (string)((new VmsSettingsService($this->conn))->get($tenantId)['environment'] ?? '');
            if ($doc['status'] === 'pending' && $doc['environment'] !== '' && $doc['environment'] !== $env) {
                return $this->record($docId, 'pending', "This was sent to the FRCS {$doc['environment']} environment. Switch back to it to find out what happened.");
            }
            $client = (new VmsSettingsService($this->conn))->client($tenantId, self::$transport);
            if (is_string($client)) {
                return $this->record($docId, $doc['status'], $client);
            }
            // Sent before without an answer: ask FRCS what happened rather than signing twice.
            if ($doc['status'] === 'pending') {
                $found = $client->lookup($doc['request_id']);
                if (!$found['ok']) {
                    return $this->record($docId, 'pending', $found['message']);
                }
                if (!empty($found['data']['invoiceNumber'])) {
                    return $this->succeed($docId, $found['data']);
                }
                if (!empty($found['data'])) {
                    return $this->record($docId, 'pending', 'FRCS answered the lookup without an invoice number.');
                }
                if (!$this->enabled($tenantId)) {
                    return $this->record($docId, 'failed', 'FRCS has no record of this request.');
                }
                $body = json_decode((string)$doc['request_json'], true);   // the very same request goes again
            } else {
                $body = $build();
            }
            if (!is_array($body)) {
                return $this->record($docId, 'failed', is_string($body) ? $body : 'The request could not be built.');
            }
            $json = (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'pending', request_json = ?, environment = ?, attempts = attempts + 1, error_message = NULL WHERE id = ?");
            $s->bind_param('ssi', $json, $env, $docId);
            if (!$s->execute()) {
                return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
            }
            $res = $client->createInvoice($body, $doc['request_id']);
            if ($res['ok']) {
                return $this->succeed($docId, $res['data']);
            }
            if (str_contains($res['message'], '2310')) {   // invalid tax label: the rates held are out of date
                $this->conn->query('UPDATE vms_settings SET tax_rates_at = NULL WHERE tenant_id = ' . $tenantId);
            }
            return $this->record($docId, $res['uncertain'] ? 'pending' : 'failed', $res['message']);
        } finally {
            $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    private function open(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo): ?array
    {
        $rid = bin2hex(random_bytes(16));
        $uid = $this->userId ?: null;
        $s = $this->conn->prepare('INSERT INTO fiscal_documents (tenant_id, source_type, source_id, invoice_type, transaction_type, copy_no, request_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('isissisi', $tenantId, $type, $id, $invoiceType, $txType, $copyNo, $rid, $uid);
        $s->execute();
        return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
    }

    private function record(int $docId, string $status, string $message): ?array
    {
        $message = mb_substr($message, 0, 1000);
        $s = $this->conn->prepare('UPDATE fiscal_documents SET status = ?, error_message = ? WHERE id = ?');
        $s->bind_param('ssi', $status, $message, $docId);
        $s->execute();
        return $this->byId($docId);
    }

    private function succeed(int $docId, array $data): ?array
    {
        $no = (string)$data['invoiceNumber'];
        $time = (string)($data['sdcDateTime'] ?? '');
        $total = (float)($data['totalAmount'] ?? 0);
        $json = (string)json_encode($data, JSON_UNESCAPED_UNICODE);
        $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'signed', sdc_invoice_number = ?, sdc_time = ?, total = ?, response_json = ?, error_message = NULL WHERE id = ?");
        $s->bind_param('ssdsi', $no, $time, $total, $json, $docId);
        $s->execute();
        return $this->byId($docId);
    }

    private function byId(int $docId): ?array
    {
        $q = $this->conn->query('SELECT * FROM fiscal_documents WHERE id = ' . $docId);
        return $q ? ($q->fetch_assoc() ?: null) : null;
    }

    /* ---------------------------------------------------------------- requests */

    private function invoice(int $tenantId, int $invoiceId): ?array
    {
        $s = $this->conn->prepare('SELECT i.*, p.tin AS party_tin FROM invoice_list i LEFT JOIN party_list p ON p.id = i.party_id AND p.tenant_id = i.tenant_id WHERE i.id = ? AND i.tenant_id = ?');
        $s->bind_param('ii', $invoiceId, $tenantId);
        $s->execute();
        return $s->get_result()->fetch_assoc() ?: null;
    }

    private function cashierName(int $tenantId): string
    {
        $name = trim($this->cashier);
        if ($name === '') {
            $q = $this->conn->query('SELECT name FROM tenants WHERE id = ' . $tenantId);
            $name = trim((string)($q ? ($q->fetch_row()[0] ?? '') : ''));
        }
        return mb_substr($name !== '' ? $name : 'System', 0, 50);
    }

    private function base(int $tenantId, string $invoiceNo, ?string $tin): array|string
    {
        $body = [
            'dateAndTimeOfIssue' => date('c'),
            'cashier'            => $this->cashierName($tenantId),
            'invoiceType'        => self::INVOICE_TYPES['normal'],
            'transactionType'    => self::TRANSACTION_TYPES['sale'],
            // Once accredited this is the POS number; the ERP's own number until then.
            'invoiceNumber'      => mb_substr(((string)((new VmsSettingsService($this->conn))->get($tenantId)['pos_number'] ?? '')) ?: $invoiceNo, 0, 60),
        ];
        $tin = trim((string)$tin);
        if ($tin !== '') {
            if (mb_strlen($tin) > 20) {
                return 'The customer TIN is longer than 20 characters.';
            }
            $body['buyerId'] = $tin;
        }
        return $body;
    }

    /**
     * Gross line totals that add up exactly to $target: a whole-document discount (or a currency conversion) is
     * spread across the lines in proportion, in cents, the spare cents going to the largest remainders. A free line
     * stays free.
     *
     * @param list<float> $gross @return list<float>
     */
    public static function spread(array $gross, float $target): array
    {
        $sum = array_sum($gross);
        $cents = (int)round($target * 100);
        $out = $rest = [];
        foreach ($gross as $i => $g) {
            $exact = $sum > 0 ? $g / $sum * $cents : 0.0;
            $out[$i] = (int)floor($exact + 1e-6);
            if ($g > 0) {
                $rest[$i] = $exact - $out[$i];
            }
        }
        arsort($rest);
        $spare = $cents - array_sum($out);
        foreach (array_keys($rest) as $i) {
            if ($spare-- <= 0) {
                break;
            }
            $out[$i]++;
        }
        return array_map(fn ($c) => $c / 100, $out);
    }

    /** @param list<array{name:string,qty:float,gross:float,rate:float,label?:string}> $lines */
    private function items(int $tenantId, array $lines, float $target): array|string
    {
        if (!$lines) {
            return 'There are no lines to sign.';
        }
        $totals = self::spread(array_column($lines, 'gross'), round($target, 2));
        if (abs(array_sum($totals) - $target) > 0.005) {
            return 'The line totals cannot be made to match the document total.';
        }
        $items = [];
        foreach ($lines as $i => $l) {
            $qty = round($l['qty'], 3);
            if ($qty < 0.001) {
                return "Line " . ($i + 1) . ': the quantity must be at least 0.001.';
            }
            $label = $this->labelForRate($tenantId, $l['rate'], (string)($l['label'] ?? ''));
            if (is_array($label)) {
                return $label['error'];
            }
            $items[] = [
                'name'        => mb_substr($l['name'] !== '' ? $l['name'] : 'Item', 0, 2048),
                'quantity'    => $qty,
                'unitPrice'   => round($totals[$i] / $qty, 2),
                'totalAmount' => $totals[$i],
                'labels'      => [$label],
            ];
        }
        return $items;
    }

    private function invoiceRequest(int $tenantId, array $inv): array|string
    {
        $body = $this->base($tenantId, (string)$inv['invoice_no'], $inv['party_tin'] ?? '');
        if (is_string($body)) {
            return $body;
        }
        $q = $this->conn->query('SELECT item_name, qty, tax_rate, tax_label, amount FROM invoice_items WHERE invoice_id = ' . (int)$inv['id'] . ' ORDER BY id');
        $untaxed = (float)$inv['tax_amount'] == 0.0;   // "No tax" invoices keep the line's rate but charge none
        $lines = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $r) {
            $lines[] = ['name' => (string)$r['item_name'], 'qty' => (float)$r['qty'], 'gross' => (float)$r['amount'],
                'rate' => $untaxed ? 0.0 : (float)$r['tax_rate'], 'label' => (string)$r['tax_label']];
        }
        // The lines must really come to the invoice total: a different total is never scaled into place.
        $rateFx = !empty($inv['currency']) ? (float)$inv['fx_rate'] : 1.0;
        $docTotal = !empty($inv['currency']) ? (float)$inv['total_fc'] : (float)$inv['total'];
        $discount = $rateFx > 0 ? (float)$inv['discount'] / $rateFx : 0.0;
        if ($lines && abs(array_sum(array_column($lines, 'gross')) - $discount - $docTotal) > max(!empty($inv['currency']) ? 0.05 : 0.02, 0.006 * count($lines))) {
            return 'The invoice total does not match its lines, so it cannot be signed.';
        }
        // invoice_list.total is in the company currency even when the lines are in another one.
        $items = $this->items($tenantId, $lines, (float)$inv['total']);
        if (is_string($items)) {
            return $items;
        }
        // Raised on credit terms: how it will be paid is not yet known.
        $paidBy = self::PAYMENT_TYPES[(string)($inv['fiscal_payment_type'] ?? '')] ?? self::PAYMENT_TYPES['other'];
        return $body + ['payment' => [['amount' => round((float)$inv['total'], 2), 'paymentType' => $paidBy]], 'items' => $items];
    }

    private function creditNoteRequest(int $tenantId, array $note): array|string
    {
        $inv = $this->invoice($tenantId, (int)$note['document_id']);
        if (!$inv) {
            return 'The invoice for this credit note was not found.';
        }
        $orig = $this->find($tenantId, 'invoice', (int)$inv['id'], 'normal', 'sale');
        if ($orig && $orig['status'] !== 'signed') {
            return 'Sign the original invoice first.';
        }
        $body = $this->base($tenantId, (string)$note['note_no'], $inv['party_tin'] ?? '');
        if (is_string($body)) {
            return $body;
        }
        $body['transactionType'] = self::TRANSACTION_TYPES['refund'];
        $body['referentDocumentNumber'] = $orig['sdc_invoice_number'] ?? self::PRE_FISCAL_REF;
        if ($orig && $orig['sdc_time'] !== '') {
            $body['referentDocumentDT'] = $orig['sdc_time'];
        }
        // Credit at the same labels the sale was signed with, where its rate points to one label.
        $sold = [];
        $rates = $this->taxRates($tenantId);
        foreach ((array)(json_decode((string)($orig['request_json'] ?? ''), true)['items'] ?? []) as $it) {
            $label = (string)($it['labels'][0] ?? '');
            if (isset($rates[$label])) {
                $sold[number_format($rates[$label]['rate'], 2)][$label] = true;
            }
        }
        $pick = fn (float $r): string => count($sold[number_format($r, 2)] ?? []) === 1 ? (string)array_key_first($sold[number_format($r, 2)]) : '';
        $q = $this->conn->query('SELECT description, qty, net, tax, tax_rate FROM credit_note_lines WHERE note_id = ' . (int)$note['id'] . ' ORDER BY id');
        $lines = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $r) {
            $lines[] = ['name' => (string)$r['description'], 'qty' => (float)$r['qty'], 'gross' => (float)$r['net'] + (float)$r['tax'], 'rate' => (float)$r['tax_rate'], 'label' => $pick((float)$r['tax_rate'])];
        }
        if (!$lines) {
            $net = (float)$note['subtotal'];
            $rate = $net > 0 ? round((float)$note['tax_amount'] / $net * 100, 2) : 0.0;
            $lines[] = ['name' => (string)$note['reason'], 'qty' => 1.0, 'gross' => (float)$note['total'], 'rate' => $rate, 'label' => $pick($rate)];
        }
        $items = $this->items($tenantId, $lines, (float)$note['total']);
        if (is_string($items)) {
            return $items;
        }
        $paidBy = self::PAYMENT_TYPES[(string)($inv['fiscal_payment_type'] ?? '')] ?? self::PAYMENT_TYPES['other'];
        return $body + ['payment' => [['amount' => round((float)$note['total'], 2), 'paymentType' => $paidBy]], 'items' => $items];
    }

    /** A copy or refund of an already signed document, built from exactly what was signed. */
    private function mirror(array $orig, string $invoiceType, string $txType): array|string
    {
        $body = json_decode((string)$orig['request_json'], true);
        if (!is_array($body)) {
            return 'The original request is not on file.';
        }
        $body['dateAndTimeOfIssue'] = date('c');
        $body['invoiceType'] = self::INVOICE_TYPES[$invoiceType];
        $body['transactionType'] = self::TRANSACTION_TYPES[$txType];
        $body['referentDocumentNumber'] = $orig['sdc_invoice_number'];
        $body['referentDocumentDT'] = $orig['sdc_time'];
        return $body;
    }

    /* ---------------------------------------------------------------- tax labels */

    /** Ask FRCS for the rates in force and keep them. Returns why it failed, or null. */
    public function refreshTaxRates(int $tenantId): ?string
    {
        $client = (new VmsSettingsService($this->conn))->client($tenantId, self::$transport);
        if (is_string($client)) {
            return $client;
        }
        $res = $client->status();
        if (!$res['ok']) {
            return $res['message'];
        }
        $labels = self::labels($res['data']['currentTaxRates'] ?? []);
        if (!$labels) {
            return 'FRCS did not send any tax rates.';
        }
        $json = (string)json_encode($labels);
        $s = $this->conn->prepare('UPDATE vms_settings SET tax_rates_json = ?, tax_rates_at = NOW() WHERE tenant_id = ?');
        $s->bind_param('si', $json, $tenantId);
        $s->execute();
        return null;
    }

    /** label => rate and name, from the currentTaxRates group of a status answer. */
    public static function labels(array $group): array
    {
        $out = [];
        foreach ((array)($group['taxCategories'] ?? []) as $c) {
            foreach ((array)($c['taxRates'] ?? []) as $r) {
                if (isset($r['label'], $r['rate'])) {
                    $out[(string)$r['label']] = ['rate' => (float)$r['rate'], 'name' => (string)($c['name'] ?? ''), 'type' => (int)($c['categoryType'] ?? 0)];
                }
            }
        }
        return $out;
    }

    public function taxRates(int $tenantId): array
    {
        $s = (new VmsSettingsService($this->conn))->get($tenantId);
        return (array)json_decode((string)($s['tax_rates_json'] ?? ''), true);
    }

    /**
     * The FRCS label for a line's rate: the one set on the company's tax code, otherwise the only percentage label
     * FRCS has at that rate. Never guessed.
     *
     * @return string|array{error:string}
     */
    public function labelForRate(int $tenantId, float $rate, string $chosen = ''): string|array
    {
        $known = $this->taxRates($tenantId);
        $at = strtotime((string)((new VmsSettingsService($this->conn))->get($tenantId)['tax_rates_at'] ?? '')) ?: 0;
        if (!$this->ratesTried && (!$known || $at < time() - 6 * 3600)) {
            $this->ratesTried = true;
            // A failed refresh keeps the rates already held.
            $why = $this->refreshTaxRates($tenantId);
            if ($why !== null && !$known) {
                return ['error' => 'The FRCS tax labels could not be read: ' . $why];
            }
            $known = $this->taxRates($tenantId);
        }
        if (!$known) {
            return ['error' => 'The FRCS tax labels could not be read.'];
        }
        $pct = number_format($rate, 2);
        if ($chosen !== '') {
            return isset($known[$chosen]) && abs($known[$chosen]['rate'] - $rate) < 0.005
                ? $chosen : ['error' => "Tax label {$chosen} is not an FRCS label for {$pct}%."];
        }
        $set = [];
        $q = $this->conn->query('SELECT fiscal_label FROM tax_codes WHERE tenant_id = ' . $tenantId
            . " AND delete_flag = 0 AND applies_to <> 'purchase' AND ROUND(rate, 2) = " . round($rate, 2));
        $codes = $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
        foreach ($codes as $r) {
            $set[] = (string)$r['fiscal_label'];
        }
        $labelled = array_values(array_unique(array_filter($set, fn ($l) => $l !== '')));
        if ($labelled) {
            // Every code at this rate must agree, or the line has to say which it is.
            if (count($labelled) > 1 || in_array('', $set, true)) {
                return ['error' => "There is more than one tax code at {$pct}%. Choose the FRCS label on the invoice line."];
            }
            if (!isset($known[$labelled[0]]) || abs($known[$labelled[0]]['rate'] - $rate) > 0.005) {
                return ['error' => "Tax label {$labelled[0]} is not an FRCS label for {$pct}%. Check the tax rates."];
            }
            return $labelled[0];
        }
        if (!$this->ratesTried && $at < time() - 60 && !array_filter($known, fn ($l) => abs($l['rate'] - $rate) < 0.005) && $this->refreshTaxRates($tenantId) === null) {
            $known = $this->taxRates($tenantId);   // a rate FRCS has introduced since the last read
        }
        $match = array_keys(array_filter($known, fn ($l) => $l['type'] === 0 && abs($l['rate'] - $rate) < 0.005));
        if (count($match) === 1) {
            return (string)$match[0];
        }
        return ['error' => "Set the FRCS label for the {$pct}% tax code (" . ($match ? 'choose from ' . implode(', ', $match) : 'FRCS has no label at this rate') . ').'];
    }
}
