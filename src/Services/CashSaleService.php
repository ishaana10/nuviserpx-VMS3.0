<?php

declare(strict_types=1);

namespace App\Services;

use mysqli;
use SystemSettings;

/**
 * A counter sale: post the invoice (which signs it with FRCS when the company uses VMS) and record that it was paid
 * in full. Everything that could stop the payment is checked before the invoice is posted. A form sends a one-time
 * token, so sending it again never makes a second invoice.
 */
class CashSaleService
{
    /** Receipt method => FRCS payment type. */
    public const METHODS = ['cash' => 'cash', 'card' => 'card', 'bank_transfer' => 'wire', 'cheque' => 'check', 'mobile_money' => 'mobile'];
    public const WALK_IN = 'Walk-in customer';

    public function __construct(
        private readonly mysqli $conn,
        private readonly SystemSettings $settings
    ) {}

    /**
     * status is 'success', 'failed' (nothing was posted) or 'partial' (the invoice is posted, the payment is not
     * recorded).
     *
     * @param array<string,mixed> $post the invoice form, plus cash_token, cash_reference and either cash_method and
     *        cash_account_id, or (paid by several methods) the lists cash_methods, cash_accounts and cash_amounts
     */
    public function sell(array $post): string
    {
        foreach (['id', 'party_id', 'cash_token', 'cash_method', 'cash_account_id', 'cash_reference', 'currency', 'invoice_date', 'total', 'tax_type', 'discount'] as $k) {
            if (isset($post[$k]) && !is_scalar($post[$k])) {
                return self::fail('Some of the details are not in a valid form. Check them and try again.');
            }
        }
        $id = (int)($post['id'] ?? 0);
        if (!$this->settings->can_access('invoices_create') || !$this->settings->can_access('payments_create')
            || ($id > 0 && !$this->settings->can_access('invoices_edit'))) {
            return self::fail('A cash sale needs permission to both create invoices and record payments.');
        }
        $token = (string)($post['cash_token'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return self::fail('Reload the page and try again.');
        }
        $tenant = (int)$this->settings->active_tenant_id();

        // A second click, a second tab on the same draft or a resend waits here for the first one to finish.
        $db = (string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
        $lock = 'cash:' . md5("{$db}:{$tenant}:" . ($id > 0 ? "i{$id}" : $token));
        $got = $this->conn->query("SELECT GET_LOCK('{$lock}', 90)");
        if (!$got || (int)$got->fetch_row()[0] !== 1) {
            return self::fail('This sale is still being processed. Check the invoice list before entering it again.');
        }
        try {
            return $this->run($post, $tenant, $id, $token);
        } finally {
            $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    private function run(array $post, int $tenant, int $id, string $token): string
    {
        if ($earlier = $this->earlier($tenant, $token)) {
            return $earlier;
        }
        $parts = self::parts($post);
        if (is_string($parts)) {
            return self::fail($parts);
        }
        $date = trim((string)($post['invoice_date'] ?? '')) ?: date('Y-m-d');
        if ($problem = $this->paymentProblem($post, $tenant, $date, array_column($parts, 'account'))) {
            return self::fail($problem);
        }
        if (count($parts) > 1 || $parts[0]['amount'] !== null) {
            // The parts must come to the sale total, worked out from the lines the way saving does.
            $total = $this->saleTotal($post);
            $sum = array_sum(array_map(static fn (array $p): int => (int)round((float)$p['amount'] * 100), $parts));
            if ($total !== null && $sum !== (int)round($total * 100)) {
                return self::fail('The payments come to ' . number_format($sum / 100, 2) . ' but the total is ' . number_format($total, 2) . '.');
            }
        }
        if ($id > 0) {
            $q = $this->conn->query("SELECT status FROM invoice_list WHERE id = {$id} AND tenant_id = {$tenant}");
            if (($q ? ($q->fetch_row()[0] ?? '') : '') !== 'draft') {
                return self::fail('Only a new invoice or a draft can be a cash sale. For a posted invoice use Record Receipt.');
            }
        }
        if (($post['party_id'] ?? '') === 'walkin') {
            $party = $this->walkInId($tenant);
            if (is_string($party)) {
                return self::fail($party);
            }
            $post['party_id'] = (string)$party;
        }

        $uid = (int)$this->settings->userdata('id');
        $s = $this->conn->prepare('INSERT INTO cash_sales (tenant_id, token, created_by) VALUES (?, ?, ?)');
        $s->bind_param('isi', $tenant, $token, $uid);
        if (!$s->execute()) {
            return $this->earlier($tenant, $token) ?? self::fail('The sale could not be started. Nothing was posted.');
        }

        // The FRCS payment type is stored with the invoice before it is signed.
        $post['status'] = 'unpaid';
        $post['due_date'] = $date;
        $post['invoice_date'] = $date;
        unset($post['stock_by_delivery'], $post['payment_split_type'], $post['payment_split_amount']);
        if (count($parts) > 1) {
            $post['fiscal_payment_type'] = 'split';
            $post['payment_split_type'] = array_map(static fn (array $p): string => self::METHODS[$p['method']], $parts);
            $post['payment_split_amount'] = array_column($parts, 'amount');
        } else {
            $post['fiscal_payment_type'] = self::METHODS[$parts[0]['method']];
        }
        try {
            $invoices = new InvoiceService($this->conn, $this->settings);
            $saved = json_decode((new ExtrafieldService($this->conn, $this->settings))
                ->around('invoice', $post, fn () => $invoices->saveInvoice($post, true)), true);
        } catch (\Throwable $e) {
            // How far it got is not known, so the token stays used.
            error_log('[cash-sale] ' . $e->getMessage());
            return self::fail('Something went wrong while posting the invoice. Check the invoice list before entering this sale again.');
        }
        if (($saved['status'] ?? '') !== 'success') {
            $this->conn->query("DELETE FROM cash_sales WHERE tenant_id = {$tenant} AND token = '{$token}'");
            return self::fail((string)($saved['msg'] ?? 'The invoice could not be saved.'));
        }
        $invoiceId = (int)$saved['id'];
        $this->conn->query("UPDATE cash_sales SET invoice_id = {$invoiceId} WHERE tenant_id = {$tenant} AND token = '{$token}'");

        $paymentId = 0;
        try {
            $inv = $this->conn->query("SELECT party_id, total FROM invoice_list WHERE id = {$invoiceId} AND tenant_id = {$tenant}")->fetch_assoc();
            $payments = new PaymentService($this->conn, $this->settings);
            // One receipt for each method and account, so each lands in the right place in the ledger.
            foreach ($parts as $p) {
                $amount = count($parts) > 1 ? $p['amount'] : number_format((float)$inv['total'], 2, '.', '');
                $paid = json_decode($payments->savePayment([
                    'type' => 'receipt', 'party_id' => (string)$inv['party_id'], 'payment_date' => $date, 'amount' => $amount,
                    'method' => $p['method'], 'bank_account_id' => $p['account'],
                    'reference' => trim((string)($post['cash_reference'] ?? '')), 'notes' => 'Cash sale',
                    'invoice_alloc' => [$invoiceId => $amount],
                ]), true);
                if (($paid['status'] ?? '') !== 'success') {
                    break;
                }
                $paymentId = $paymentId ?: (int)$paid['id'];
            }
        } catch (\Throwable $e) {
            error_log('[cash-sale] ' . $e->getMessage());
            $paid = ['msg' => 'Something went wrong while recording it.'];
        }
        if (($paid['status'] ?? '') !== 'success') {
            return $this->partial($tenant, $invoiceId, trim((string)($paid['msg'] ?? '')));
        }
        // Set only once every part is in: a token without it is reported as partly paid.
        $this->conn->query('UPDATE cash_sales SET payment_id = ' . $paymentId . " WHERE tenant_id = {$tenant} AND token = '{$token}'");
        return $this->done($tenant, $invoiceId, $paymentId);
    }

    /**
     * How the customer paid. An amount is null when one method pays the whole sale.
     *
     * @return list<array{method:string,account:string,amount:?string}>|string the parts, or what is wrong with them
     */
    private static function parts(array $post): array|string
    {
        if (!isset($post['cash_amounts'])) {
            $method = (string)($post['cash_method'] ?? '');
            return isset(self::METHODS[$method])
                ? [['method' => $method, 'account' => (string)($post['cash_account_id'] ?? ''), 'amount' => null]]
                : 'Choose how the customer paid.';
        }
        $methods = $post['cash_methods'] ?? null;
        $accounts = $post['cash_accounts'] ?? [];
        $amounts = $post['cash_amounts'];
        if (!is_array($methods) || !is_array($accounts) || !is_array($amounts) || !$methods
            || count($methods) !== count($amounts) || count($methods) > \App\Support\SplitPayment::MAX_ROWS) {
            return 'The payments are not in a valid form. Reload the page and try again.';
        }
        $parts = [];
        foreach ($methods as $k => $method) {
            $account = $accounts[$k] ?? '';
            $amount = $amounts[$k] ?? '';
            if (!is_string($method) || !isset(self::METHODS[$method]) || !is_scalar($account)) {
                return 'Choose how the customer paid.';
            }
            if (!is_scalar($amount) || preg_match('/^(\d{1,10}(\.\d{0,2})?|\.\d{1,2})$/D', trim((string)$amount)) !== 1 || (float)$amount <= 0) {
                return 'Each payment amount must be above zero, with at most two decimals.';
            }
            $parts[] = ['method' => $method, 'account' => (string)$account, 'amount' => number_format((float)$amount, 2, '.', '')];
        }
        return $parts;
    }

    /** The total the lines come to, or null when saving will refuse them anyway. */
    private function saleTotal(array $post): ?float
    {
        $rows = [];
        foreach ((array)$post['item_name'] as $k => $name) {
            if (!is_scalar($name) || trim((string)$name) === '') {
                continue;
            }
            $rows[$k] = ['qty' => $post['item_qty'][$k] ?? 1, 'price' => $post['item_price'][$k] ?? 0,
                'discount_pct' => $post['item_discount_pct'][$k] ?? 0, 'tax_rate' => $post['item_tax_rate'][$k] ?? 0];
            foreach ($rows[$k] as $v) {
                if (!is_scalar($v)) {
                    return null;
                }
            }
        }
        $t = InvoiceService::computeTotals($rows, (string)$post['tax_type'], (float)($post['discount'] ?? 0));
        return isset($t['error']) ? null : (float)$t['total'];
    }

    /** What this token already did, or null when it is new. */
    private function earlier(int $tenant, string $token): ?string
    {
        $q = $this->conn->query("SELECT invoice_id, payment_id FROM cash_sales WHERE tenant_id = {$tenant} AND token = '{$token}'");
        $row = $q ? $q->fetch_assoc() : null;
        if (!$row) {
            return null;
        }
        if (!$row['invoice_id']) {
            return self::fail('This sale was already sent. Check the invoice list before entering it again.');
        }
        return $row['payment_id'] ? $this->done($tenant, (int)$row['invoice_id'], (int)$row['payment_id'])
            : $this->partial($tenant, (int)$row['invoice_id'], '');
    }

    /** The invoice's number and where FRCS signing stands. @return array{0:string,1:string,2:bool} [number, words, printable] */
    private function state(int $tenant, int $invoiceId): array
    {
        $no = (string)($this->conn->query("SELECT invoice_no FROM invoice_list WHERE id = {$invoiceId} AND tenant_id = {$tenant}")->fetch_row()[0] ?? '');
        $fiscal = new FiscalisationService($this->conn);
        foreach ($fiscal->documents($tenant, 'invoice', $invoiceId) as $d) {
            if ($d['status'] === 'signed' && $d['invoice_type'] === 'normal' && $d['transaction_type'] === 'sale') {
                return [$no, " Signed by FRCS: {$d['sdc_invoice_number']}.", true];
            }
        }
        if ($fiscal->outputProblem($tenant, 'invoice', $invoiceId) === null) {
            return [$no, '', true];
        }
        foreach ($fiscal->documents($tenant, 'invoice', $invoiceId) as $d) {
            if ($d['status'] !== 'void' && !empty($d['needs_action'])) {
                return [$no, ' FRCS refused it and it needs attention: ' . $d['error_message'] . ' No receipt can be printed until it is signed.', false];
            }
        }
        return [$no, ' FRCS has not signed it yet: it is queued, and no receipt can be printed until it is signed.', false];
    }

    private function done(int $tenant, int $invoiceId, int $paymentId): string
    {
        [$no, $words, $printable] = $this->state($tenant, $invoiceId);
        return (string)json_encode(['status' => 'success', 'invoice_id' => $invoiceId, 'payment_id' => $paymentId, 'printable' => $printable,
            'print_url' => $printable ? 'invoices/cash_receipt.php?id=' . $invoiceId : '',
            'msg' => "Cash sale recorded: invoice {$no}, paid in full.{$words}"]);
    }

    private function partial(int $tenant, int $invoiceId, string $why): string
    {
        [$no, $words] = $this->state($tenant, $invoiceId);
        $inv = $this->conn->query("SELECT total, paid_amount FROM invoice_list WHERE id = {$invoiceId} AND tenant_id = {$tenant}")->fetch_assoc();
        $got = (float)($inv['paid_amount'] ?? 0);
        $what = $got > 0.004
            ? 'only ' . number_format($got, 2) . ' of ' . number_format((float)$inv['total'], 2) . ' was recorded'
            : 'the payment was NOT recorded';
        return (string)json_encode(['status' => 'partial', 'invoice_id' => $invoiceId,
            'msg' => "Invoice {$no} was posted, but {$what}." . ($why !== '' ? " {$why}" : '') . $words
                . ' Do not enter this sale again: open the invoice and use Record Receipt' . ($got > 0.004 ? ' for the rest.' : '.')]);
    }

    /** Why the payment could not be recorded, checked before anything is posted. */
    private function paymentProblem(array $post, int $tenant, string $date, array $accounts): ?string
    {
        if ((new FxService($this->conn, $this->settings))->isForeign(strtoupper(trim((string)($post['currency'] ?? ''))))) {
            return 'A cash sale is in the company currency. For another currency, post the invoice and record the receipt.';
        }
        // With the lines and tax type present, saving checks the total against the lines.
        if (!isset($post['tax_type']) || !is_array($post['item_name'] ?? null) || (float)($post['total'] ?? 0) <= 0) {
            return 'The sale total must be above zero.';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return 'The invoice date is not a real date.';
        }
        if (mb_strlen(trim((string)($post['cash_reference'] ?? ''))) > 100) {
            return 'The reference can be at most 100 characters.';
        }
        $defaults = new AccountDefaultsService($this->conn, $this->settings);
        if ($defaults->resolve('receivable') <= 0) {
            return AccountDefaultsService::missing('receivable');
        }
        foreach ($accounts as $chosen) {
            $bank = (int)$chosen;
            if ($bank > 0) {
                $q = $this->conn->query("SELECT 1 FROM account_list WHERE id = {$bank} AND tenant_id = {$tenant} AND delete_flag = 0 AND type = 'Bank'");
                if (!$q || $q->num_rows === 0) {
                    return 'Choose a bank or cash account from this company.';
                }
            }
            $account = $bank > 0 ? $bank : (int)$defaults->resolve('cash');
            if ($account <= 0) {
                return AccountDefaultsService::missing('cash');
            }
            if (($cur = (new FxService($this->conn, $this->settings))->bankCurrency($account)) !== null) {
                return "That account holds {$cur}. Choose a company-currency account.";
            }
        }
        return PeriodLockService::guardDocument($this->conn, $tenant, $date, 'payment_list', 0);
    }

    /** The company's walk-in customer, made the first time it is needed. Returns its id, or why it could not be made. */
    public function walkInId(int $tenant): int|string
    {
        $db = (string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
        $lock = 'walkin:' . md5("{$db}:{$tenant}");
        $this->conn->query("SELECT GET_LOCK('{$lock}', 10)");
        try {
            $q = $this->conn->query("SELECT id FROM party_list WHERE tenant_id = {$tenant} AND type = 'customer' AND delete_flag = 0
                AND LOWER(TRIM(name)) = '" . strtolower(self::WALK_IN) . "' ORDER BY id LIMIT 1");
            if ($q && ($row = $q->fetch_row())) {
                return (int)$row[0];
            }
            $made = json_decode((new PartyService($this->conn, $this->settings))->saveParty(['name' => self::WALK_IN, 'type' => 'customer']), true);
            return ($made['status'] ?? '') === 'success' ? (int)$made['id'] : (string)($made['msg'] ?? 'The walk-in customer could not be created.');
        } finally {
            $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    private static function fail(string $msg): string
    {
        return (string)json_encode(['status' => 'failed', 'msg' => $msg]);
    }
}
