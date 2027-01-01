<?php

declare(strict_types=1);

namespace App\Services;

use mysqli;
use SystemSettings;

/**
 * Money received on a quote or sales order before the goods or service are supplied.
 *
 * The money is held as a customer deposit, not income; its VAT is due when it is received. When the order is invoiced
 * the deposit is used against the invoice (and the VAT taken off again, because the invoice charges the whole of it).
 * FRCS is sent an Advance Sale for each advance and an Advance Refund when one is given back.
 */
final class AdvanceService
{
    public const DEPOSITS_ACCOUNT = 'Customer Deposits';

    public function __construct(private readonly mysqli $conn, private readonly SystemSettings $settings) {}

    /* ---------------------------------------------------------------- reading */

    /** Every advance of an order, oldest first. @return list<array<string,mixed>> */
    public static function ofOrder(mysqli $conn, int $tenantId, int $orderId): array
    {
        return self::rows($conn, "a.tenant_id = {$tenantId} AND a.order_id = {$orderId}");
    }

    /** The advances used against an invoice, oldest first. @return list<array<string,mixed>> */
    public static function ofInvoice(mysqli $conn, int $tenantId, int $invoiceId): array
    {
        return self::rows($conn, "a.tenant_id = {$tenantId} AND a.invoice_id = {$invoiceId}");
    }

    public static function one(mysqli $conn, int $tenantId, int $paymentId): ?array
    {
        return self::rows($conn, "a.tenant_id = {$tenantId} AND a.payment_id = {$paymentId}")[0] ?? null;
    }

    private static function rows(mysqli $conn, string $where): array
    {
        $q = $conn->query("SELECT a.*, p.payment_no, p.amount, p.method, p.payment_date, p.status, p.journal_id, p.party_id
            FROM sales_advances a INNER JOIN payment_list p ON p.id = a.payment_id AND p.tenant_id = a.tenant_id
            WHERE {$where} ORDER BY a.payment_id");
        return $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
    }

    /** What has been received on an order and not given back. */
    public static function held(mysqli $conn, int $tenantId, int $orderId): float
    {
        $sum = 0.0;
        foreach (self::ofOrder($conn, $tenantId, $orderId) as $a) {
            $sum += $a['status'] === 'cancelled' ? 0.0 : (float)$a['amount'];
        }
        return round($sum, 2);
    }

    /**
     * An amount of an order split over its tax rates, in proportion to what each rate comes to.
     *
     * @return list<array{name:string,qty:float,gross:float,rate:float,label:string}>
     */
    public static function lines(mysqli $conn, int $tenantId, int $orderId, float $amount): array
    {
        $o = $conn->query("SELECT order_no, tax_amount FROM sales_order_list WHERE id = {$orderId} AND tenant_id = {$tenantId}")->fetch_assoc();
        if (!$o) {
            return [];
        }
        $untaxed = (float)$o['tax_amount'] == 0.0;
        $by = [];
        $q = $conn->query("SELECT qty, unit_price, tax_rate, tax_label FROM sales_order_items WHERE sales_order_id = {$orderId} ORDER BY id");
        while ($q && ($l = $q->fetch_assoc())) {
            $rate = $untaxed ? 0.0 : (float)$l['tax_rate'];
            $key = number_format($rate, 2) . '|' . (string)$l['tax_label'];
            $by[$key] ??= ['name' => "Advance on {$o['order_no']}", 'qty' => 1.0, 'gross' => 0.0, 'rate' => $rate, 'label' => (string)$l['tax_label']];
            $by[$key]['gross'] += (float)$l['qty'] * (float)$l['unit_price'] * (1 + $rate / 100);
        }
        $by = array_values(array_filter($by, static fn (array $l): bool => $l['gross'] > 0));
        $parts = FiscalisationService::spread(array_column($by, 'gross'), $amount);
        foreach ($by as $i => &$l) {
            $l['gross'] = $parts[$i];
        }
        unset($l);
        return array_values(array_filter($by, static fn (array $l): bool => $l['gross'] > 0));
    }

    /** The screen actions record_advance and refund_advance. */
    public function posted(string $action): string
    {
        $id = \App\Support\Input::int($_POST['id'] ?? 0);
        return $action === 'record_advance' ? $this->record($id, $_POST) : $this->refund($id, ($_POST['mistake'] ?? '') === '1');
    }

    /* ---------------------------------------------------------------- receiving */

    /** Take money on an order. $post: amount, method, advance_date, bank_account_id. */
    public function record(int $orderId, array $post): string
    {
        $t = $this->tenantId();
        foreach (['amount', 'method', 'advance_date', 'bank_account_id'] as $k) {
            if (isset($post[$k]) && !is_scalar($post[$k])) {
                return $this->fail('Some of the details are not in a valid form.');
            }
        }
        $order = $this->conn->query("SELECT * FROM sales_order_list WHERE id = {$orderId} AND tenant_id = {$t}")->fetch_assoc();
        if (!$order) {
            return $this->fail('Order not found.');
        }
        if (in_array($order['type'], ['po', 'purchase_order'], true) || !in_array($order['status'], ['proforma', 'draft', 'confirmed'], true)) {
            return $this->fail('Advances are taken on an open quote or sales order. Once it is invoiced, record a receipt against the invoice.');
        }
        if (!empty($order['delivery_mode'])) {
            return $this->fail('This order is invoiced delivery by delivery, so an advance cannot be taken on it.');
        }
        if ($why = QuotationService::acceptProblem($order, date('Y-m-d'))) {
            return $this->fail($why);
        }
        $amount = trim((string)($post['amount'] ?? ''));
        if (preg_match('/^(\d{1,10}(\.\d{0,2})?|\.\d{1,2})$/D', $amount) !== 1 || (float)$amount <= 0) {
            return $this->fail('Enter the amount received, above zero with at most two decimals.');
        }
        $amount = round((float)$amount, 2);
        $room = round((float)$order['total'] - self::held($this->conn, $t, $orderId), 2);
        if ($amount > $room + 0.004) {
            return $this->fail('Only ' . number_format(max(0.0, $room), 2) . ' of this order is still to be paid.');
        }
        $method = (string)($post['method'] ?? 'cash');
        if (!isset(FiscalisationService::PAYMENT_TYPES[$method])) {
            return $this->fail('Choose how the money was received.');
        }
        $date = (string)($post['advance_date'] ?? '') ?: date('Y-m-d');
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $this->fail('The date received is not a real date.');
        }
        if ($lock = PeriodLockService::guard($this->conn, $t, $date)) {
            return $this->fail($lock);
        }
        $defaults = new AccountDefaultsService($this->conn, $this->settings);
        $bank = (int)($post['bank_account_id'] ?? 0);
        if ($bank > 0) {
            $bk = $this->conn->query("SELECT 1 FROM account_list WHERE id = {$bank} AND tenant_id = {$t} AND delete_flag = 0 AND type = 'Bank'");
            if (!$bk || $bk->num_rows === 0) {
                return $this->fail('Choose a bank or cash account from this company.');
            }
        }
        $cash = $bank ?: $defaults->resolve('cash');
        if ($cash <= 0) {
            return $this->fail(AccountDefaultsService::missing('cash'));
        }
        $tax = 0.0;
        foreach (self::lines($this->conn, $t, $orderId, $amount) as $l) {
            $tax += round($l['gross'] * $l['rate'] / (100 + $l['rate']), 2);
        }
        $tax = round($tax, 2);
        [$deposits, $vat] = $this->accounts($tax);
        if ($deposits <= 0 || ($tax > 0 && $vat <= 0)) {
            return $this->fail('The ' . self::DEPOSITS_ACCOUNT . ' or VAT account could not be created.');
        }
        $no = SequenceService::documentNo($this->conn, $t, 'payment_list', 'payment_no', 'REC-' . date('Ym') . '-', 'receipt-' . date('Ym'));
        $lines = [[$cash, TaxService::DEBIT, $amount], [$deposits, TaxService::CREDIT, round($amount - $tax, 2)]];
        if ($tax > 0) {
            $lines[] = [$vat, TaxService::CREDIT, $tax];
        }
        $user = (int)$this->settings->userdata('id');

        $this->conn->begin_transaction();
        try {
            $journal = $this->journal($date, "Advance {$no} on order {$order['order_no']}", $lines);
            $s = $this->conn->prepare("INSERT INTO payment_list (tenant_id, payment_no, type, party_id, bank_account_id, payment_date, amount, method, reference, status, currency, journal_id, created_by)
                VALUES (?, ?, 'receipt', ?, NULLIF(?, 0), ?, ?, ?, ?, 'posted', ?, ?, ?)");
            $party = (int)$order['party_id'];
            $reference = (string)$order['order_no'];
            $currency = (new FxService($this->conn, $this->settings))->baseCurrency();
            $s->bind_param('isiisdsssii', $t, $no, $party, $bank, $date, $amount, $method, $reference, $currency, $journal, $user);
            if (!$s->execute()) {
                throw new \RuntimeException('The receipt could not be saved.');
            }
            $id = (int)$this->conn->insert_id;
            $a = $this->conn->prepare('INSERT INTO sales_advances (payment_id, tenant_id, order_id, tax_amount) VALUES (?, ?, ?, ?)');
            $a->bind_param('iiid', $id, $t, $orderId, $tax);
            if (!$a->execute()) {
                throw new \RuntimeException('The advance could not be saved.');
            }
            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollback();
            return $this->fail('The advance could not be saved. Nothing was changed.');
        }
        $this->settings->log_audit('Received advance', 'Payments', "{$no}: " . number_format($amount, 2) . " on order {$order['order_no']}.");
        $msg = "Advance {$no} recorded." . $this->said($this->fiscal()->signAdvance($t, $id), 'FRCS advance invoice');
        return json_encode(['status' => 'success', 'id' => $id, 'msg' => $msg]);
    }

    /* ---------------------------------------------------------------- giving back */

    /** Give an advance back, or ($mistake) cancel one that was entered in error. */
    public function refund(int $paymentId, bool $mistake): string
    {
        $t = $this->tenantId();
        $a = self::one($this->conn, $t, $paymentId);
        if (!$a) {
            return $this->fail('Advance not found.');
        }
        if ($a['status'] === 'cancelled') {
            return $this->fail('This advance has already been refunded.');
        }
        if ($a['invoice_id']) {
            return $this->fail('This advance has been used on an invoice. Cancel the invoice first, or raise a credit note.');
        }
        $date = date('Y-m-d') < $a['payment_date'] ? (string)$a['payment_date'] : date('Y-m-d');
        if ($lock = PeriodLockService::guard($this->conn, $t, $date)) {
            return $this->fail($lock);
        }
        // Find out about an unanswered signing first: a signed advance needs a fiscal refund.
        foreach ($this->fiscal()->documents($t, 'advance', $paymentId) as $d) {
            if ($d['status'] === 'pending' && ($this->fiscal()->retry($t, (int)$d['id'])['status'] ?? '') === 'pending') {
                return $this->fail('FRCS may have signed this advance and cannot be reached to confirm. Try again shortly.');
            }
        }
        if (!$this->reverse((int)$a['journal_id'], $date)) {
            return $this->fail('The receipt could not be reversed in the ledger.');
        }
        $this->conn->query("UPDATE payment_list SET status = 'cancelled' WHERE id = {$paymentId} AND tenant_id = {$t}");
        $flag = $mistake ? 1 : 0;
        $s = $this->conn->prepare('UPDATE sales_advances SET refunded_date = ?, by_mistake = ? WHERE payment_id = ? AND tenant_id = ?');
        $s->bind_param('siii', $date, $flag, $paymentId, $t);
        $s->execute();
        $this->settings->log_audit($mistake ? 'Cancelled advance' : 'Refunded advance', 'Payments', (string)$a['payment_no']);
        $this->fiscal()->voidUnsigned($t, 'advance', $paymentId);
        $msg = "Advance {$a['payment_no']} " . ($mistake ? 'cancelled.' : 'refunded.')
            . $this->said($this->fiscal()->refundAdvance($t, $paymentId), 'FRCS advance refund');
        return json_encode(['status' => 'success', 'msg' => $msg]);
    }

    /* ---------------------------------------------------------------- the final invoice */

    /** Use an order's advances against the invoice just raised from it. Returns why it failed, or null. */
    public function apply(int $orderId, int $invoiceId, string $date): ?string
    {
        $t = $this->tenantId();
        $waiting = array_filter(self::ofOrder($this->conn, $t, $orderId), static fn (array $a): bool => $a['status'] !== 'cancelled' && !$a['invoice_id']);
        if (!$waiting) {
            return null;
        }
        $receivable = (new AccountDefaultsService($this->conn, $this->settings))->resolve('receivable');
        if ($receivable <= 0) {
            return AccountDefaultsService::missing('receivable');
        }
        $this->conn->begin_transaction();
        try {
            foreach ($waiting as $a) {
                $id = (int)$a['payment_id'];
                $amount = (float)$a['amount'];
                $tax = (float)$a['tax_amount'];
                [$deposits, $vat] = $this->accounts($tax);
                $lines = [[$deposits, TaxService::DEBIT, round($amount - $tax, 2)], [$receivable, TaxService::CREDIT, $amount]];
                if ($tax > 0) {
                    $lines[] = [$vat, TaxService::DEBIT, $tax];
                }
                $journal = $this->journal($date, "Advance {$a['payment_no']} used on invoice", $lines);
                $s = $this->conn->prepare('UPDATE sales_advances SET invoice_id = ?, applied_date = ?, apply_journal_id = ? WHERE payment_id = ? AND tenant_id = ?');
                $s->bind_param('isiii', $invoiceId, $date, $journal, $id, $t);
                if (!$s->execute() || !$this->conn->query("INSERT INTO payment_allocations (payment_id, invoice_id, amount) VALUES ({$id}, {$invoiceId}, " . number_format($amount, 2, '.', '') . ')')) {
                    throw new \RuntimeException('The advance could not be used.');
                }
            }
            (new PaymentService($this->conn, $this->settings))->refreshInvoice($invoiceId);
            $this->conn->commit();
        } catch (\Throwable $e) {
            $this->conn->rollback();
            return 'The advances could not be put against the invoice.';
        }
        return null;
    }

    /** What advances make up of an invoice's receipts. */
    public function appliedTo(int $invoiceId): float
    {
        return round(array_sum(array_column(self::ofInvoice($this->conn, $this->tenantId(), $invoiceId), 'amount')), 2);
    }

    /** Hold an invoice's advances on the order again (the invoice is being cancelled). */
    public function release(int $invoiceId, string $date): void
    {
        $t = $this->tenantId();
        $used = self::ofInvoice($this->conn, $t, $invoiceId);
        if (!$used) {
            return;
        }
        foreach ($used as $a) {
            $id = (int)$a['payment_id'];
            $this->reverse((int)$a['apply_journal_id'], $date < $a['applied_date'] ? (string)$a['applied_date'] : $date);
            $this->conn->query("DELETE FROM payment_allocations WHERE payment_id = {$id} AND invoice_id = {$invoiceId}");
            $this->conn->query("UPDATE sales_advances SET invoice_id = NULL, applied_date = NULL, apply_journal_id = NULL WHERE payment_id = {$id} AND tenant_id = {$t}");
        }
        (new PaymentService($this->conn, $this->settings))->refreshInvoice($invoiceId);
    }

    /* ---------------------------------------------------------------- */

    private function tenantId(): int
    {
        return (int)$this->settings->active_tenant_id();
    }

    private function fiscal(): FiscalisationService
    {
        return new FiscalisationService($this->conn, (int)$this->settings->userdata('id'),
            trim($this->settings->userdata('firstname') . ' ' . $this->settings->userdata('lastname')));
    }

    private function fail(string $msg): string
    {
        return json_encode(['status' => 'failed', 'msg' => $msg]);
    }

    private function said(?array $doc, string $what): string
    {
        if (!$doc) {
            return '';
        }
        return $doc['status'] === 'signed' ? " {$what}: {$doc['sdc_invoice_number']}." : " The {$what} is not yet signed: {$doc['error_message']}";
    }

    /** @return array{0:int,1:int} the deposits account and (when there is tax) the output VAT account */
    private function accounts(float $tax): array
    {
        $t = $this->tenantId();
        $name = self::DEPOSITS_ACCOUNT;
        $find = $this->conn->prepare('SELECT id FROM account_list WHERE tenant_id = ? AND delete_flag = 0 AND name = ? LIMIT 1');
        $find->bind_param('is', $t, $name);
        $find->execute();
        $deposits = (int)($find->get_result()->fetch_assoc()['id'] ?? 0);
        if ($deposits === 0) {
            (new AccountService($this->conn, $this->settings))->saveAccount(['name' => $name, 'type' => 'Current Liability',
                'description' => 'Money received from customers before the sale is invoiced', 'status' => 1]);
            $find->execute();
            $deposits = (int)($find->get_result()->fetch_assoc()['id'] ?? 0);
        }
        return [$deposits, $tax > 0 ? (new TaxService($this->conn, $this->settings))->controlAccount('output') : 0];
    }

    private function journal(string $date, string $description, array $lines): int
    {
        $t = $this->tenantId();
        $code = SequenceService::journalCode($this->conn, $t);
        $user = (int)$this->settings->userdata('id');
        $s = $this->conn->prepare('INSERT INTO journal_entries (tenant_id, code, journal_date, description, user_id) VALUES (?, ?, ?, ?, ?)');
        $s->bind_param('isssi', $t, $code, $date, $description, $user);
        $ok = $s->execute();
        $id = (int)$this->conn->insert_id;
        if (!$ok || $id <= 0 || !(new TaxService($this->conn, $this->settings))->writeLines($id, $lines)) {
            throw new \RuntimeException('The journal could not be posted.');
        }
        return $id;
    }

    private function reverse(int $journalId, string $date): bool
    {
        if ($journalId <= 0) {
            return true;
        }
        $res = json_decode((new JournalService($this->conn, $this->settings))->reverseJournal($journalId, $date, true), true);
        return ($res['status'] ?? '') === 'success';
    }
}
