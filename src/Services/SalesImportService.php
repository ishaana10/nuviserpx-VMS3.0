<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Features;
use mysqli;
use SystemSettings;

/**
 * Sales read from a CSV file (article, price, quantity, grouped into sales by a reference). The file is checked in
 * full first; each sale without a problem is then posted through InvoiceService, so the ledger, stock and fiscal
 * signing behave as for a typed invoice. A sale reference is used once per company: sending the file again never
 * posts or signs a sale twice.
 */
class SalesImportService
{
    public const MAX_BYTES = 1048576;
    public const MAX_LINES = 1000;
    public const MAX_SALES = 200;
    public const MAX_SALE_LINES = 100;
    /** Seconds after which no further sale is started; the same file sent again carries on. */
    public const TIME_BUDGET = 90;

    /** field => accepted headings (compared without case, spaces or punctuation) */
    private const COLUMNS = [
        'sale_ref'  => ['saleref', 'salereference', 'reference', 'ref', 'receiptno', 'saleno'],
        'article'   => ['article', 'articleid', 'sku', 'productcode', 'code', 'itemcode', 'barcode', 'gtin'],
        'quantity'  => ['quantity', 'qty'],
        'price'     => ['price', 'unitprice'],
        'discount'  => ['discount', 'discountpercent', 'discountpct'],
        'tax_rate'  => ['taxrate', 'vatrate', 'vat', 'tax'],
        'tax_label' => ['taxlabel', 'label'],
        'customer'  => ['customer', 'customercode', 'customername'],
        'payment'   => ['paymenttype', 'payment', 'paidby', 'paymentmethod'],
        'date'      => ['date', 'saledate', 'invoicedate'],
    ];
    private const REQUIRED = ['sale_ref', 'article', 'quantity', 'price'];

    private const PAYMENTS = [
        '' => 'other', 'other' => 'other', 'onaccount' => 'other', 'credit' => 'other',
        'cash' => 'cash', 'card' => 'card', 'creditcard' => 'card', 'debitcard' => 'card', 'eftpos' => 'card',
        'cheque' => 'check', 'check' => 'check', 'banktransfer' => 'wire', 'wiretransfer' => 'wire', 'wire' => 'wire',
        'voucher' => 'voucher', 'mobilemoney' => 'mobile', 'mobile' => 'mobile',
    ];

    public function __construct(
        private readonly mysqli $conn,
        private readonly SystemSettings $settings
    ) {}

    /** The import screen's request. @param array<string,mixed>|null $file an entry of $_FILES */
    public function upload(?array $file, array $post): string
    {
        $fail = static fn (string $m): string => (string)json_encode(['status' => 'failed', 'msg' => $m]);
        if (!$this->settings->can_access('invoices_create')) {
            return $fail('You do not have permission to create invoices.');
        }
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            return $fail('Choose a CSV file to upload.');
        }
        if (!in_array(strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)), ['csv', 'txt'], true)) {
            return $fail('The file must be a .csv file. In Excel, use Save As and choose CSV.');
        }
        if ((int)$file['size'] > self::MAX_BYTES) {
            return $fail('The file is larger than 1 MB. Split it into smaller files.');
        }
        $mode = $post['price_mode'] ?? '';
        @set_time_limit(300);
        $res = $this->run((string)file_get_contents((string)$file['tmp_name']), is_string($mode) ? $mode : '', !empty($post['dry_run']));
        if ($res['fatal'] !== null) {
            return $fail($res['fatal']);
        }
        $c = $res['counts'];
        $msg = !empty($post['dry_run'])
            ? "Checked: {$c['new']} sale(s) ready, {$c['exists']} already imported, {$c['error']} with problems. Nothing has been saved yet."
            : "Imported: {$c['created']} sale(s) invoiced, {$c['exists']} already imported, " . ($c['error'] + $c['failed']) . ' not imported'
                . ($c['not_done'] ? ", {$c['not_done']} not started yet: import the same file again to continue" : '') . '.';
        return (string)json_encode(['status' => 'success', 'msg' => $msg] + $res);
    }

    /**
     * @param string $priceMode 'inclusive' (prices include VAT), 'exclusive' (VAT is added) or 'none'
     * @return array{fatal:?string,sales:list<array<string,mixed>>,counts:array<string,int>,unknown:list<string>}
     */
    public function run(string $csv, string $priceMode, bool $dryRun, int $budget = self::TIME_BUDGET): array
    {
        $res = ['fatal' => null, 'sales' => [], 'counts' => ['new' => 0, 'created' => 0, 'exists' => 0, 'error' => 0, 'failed' => 0, 'not_done' => 0], 'unknown' => []];
        $fatal = static function (string $m) use (&$res): array {
            $res['fatal'] = $m;
            return $res;
        };
        if (!in_array($priceMode, ['inclusive', 'exclusive', 'none'], true)) {
            return $fatal('Choose whether the prices in the file include VAT.');
        }
        $rows = ImportService::parseCsv($csv);
        if (count($rows) < 2) {
            return $fatal('The file has no data rows. The first row must be the column headings.');
        }
        if (count($rows) - 1 > self::MAX_LINES) {
            return $fatal('The file has more than ' . self::MAX_LINES . ' lines. Split it into smaller files.');
        }
        [$map, $res['unknown'], $missing] = self::headings(array_shift($rows));
        if ($missing) {
            return $fatal('These columns are required but were not found: ' . implode(', ', $missing) . '.');
        }
        $tenant = (int)$this->settings->active_tenant_id();
        $defaults = new AccountDefaultsService($this->conn, $this->settings);
        foreach (['receivable', 'revenue'] as $k) {
            if ($defaults->resolve($k) <= 0) {
                return $fatal(AccountDefaultsService::missing($k));
            }
        }

        // Group the lines into sales by reference.
        $sales = [];
        $loose = [];
        foreach ($rows as $i => $cells) {
            $raw = array_fill_keys(array_keys(self::COLUMNS), '');
            foreach ($map as $col => $field) {
                $raw[$field] = trim((string)($cells[$col] ?? ''));
            }
            $raw['line'] = $i + 2;
            $ref = $raw['sale_ref'];
            if ($ref === '' || mb_strlen($ref) > 60) {
                $loose[] = ['ref' => mb_substr($ref, 0, 60), 'status' => 'error', 'invoice_id' => 0, 'invoice_no' => '', 'total' => null, 'messages' => [],
                    'lines' => [['line' => $raw['line'], 'article' => $raw['article'], 'name' => '', 'qty' => $raw['quantity'], 'price' => $raw['price'],
                        'messages' => [$ref === '' ? 'The sale reference is missing.' : 'The sale reference can be at most 60 characters.']]]];
                continue;
            }
            $sales[mb_strtolower($ref)][] = $raw;
        }
        if (count($sales) > self::MAX_SALES) {
            return $fatal('The file has more than ' . self::MAX_SALES . ' sales. Split it into smaller files.');
        }

        $lock = 'salesimport:' . md5((string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '') . ":{$tenant}");
        if (!$dryRun) {
            $got = $this->conn->query("SELECT GET_LOCK('{$lock}', 5)");
            if (!$got || (int)$got->fetch_row()[0] !== 1) {
                return $fatal('Another import is running for this company. Wait for it to finish, then try again.');
            }
        }
        try {
            $started = time();
            $need = [];
            foreach ($sales as $lines) {
                $sale = $this->check($tenant, $lines, $priceMode, $need);
                $post = $sale['post'] ?? null;
                unset($sale['post']);
                if ($sale['status'] === 'new' && !$dryRun) {
                    if (time() - $started >= $budget) {
                        $sale['status'] = 'not_done';
                        $sale['messages'][] = 'Not started. Import the same file again to continue.';
                    } else {
                        $sale = $this->post($tenant, $sale, (array)$post);
                    }
                }
                unset($sale['hash']);
                $res['sales'][] = $sale;
            }
            array_push($res['sales'], ...$loose);
        } finally {
            if (!$dryRun) {
                $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
            }
        }
        foreach ($res['sales'] as $s) {
            $res['counts'][$s['status']]++;
        }
        if (!$dryRun) {
            $c = $res['counts'];
            $this->settings->log_audit('Imported sales', 'Invoices', "{$c['created']} invoiced, {$c['exists']} already imported, " . ($c['error'] + $c['failed']) . " not imported, {$c['not_done']} not started.");
        }
        return $res;
    }

    /** @return array{0:array<int,string>,1:list<string>,2:list<string>} column => field, unused headings, missing fields */
    private static function headings(array $header): array
    {
        $map = [];
        $unknown = [];
        foreach ($header as $i => $h) {
            $key = preg_replace('/[^a-z0-9]/', '', strtolower((string)$h)) ?? '';
            $found = null;
            foreach (self::COLUMNS as $field => $aliases) {
                if (in_array($key, $aliases, true)) {
                    $found = $field;
                    break;
                }
            }
            if ($found !== null && !in_array($found, $map, true)) {
                $map[$i] = $found;
            } elseif (trim((string)$h) !== '') {
                $unknown[] = (string)$h;
            }
        }
        return [$map, $unknown, array_values(array_diff(self::REQUIRED, $map))];
    }

    /**
     * One sale of the file: what it will post, or what is wrong with it. $need gathers the stock the ready sales
     * take, so that two sales cannot both be promised the same units.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<int,float> $need
     */
    private function check(int $tenant, array $rows, string $mode, array &$need): array
    {
        $ref = (string)$rows[0]['sale_ref'];
        $sale = ['ref' => $ref, 'status' => 'new', 'invoice_id' => 0, 'invoice_no' => '', 'total' => null, 'messages' => [], 'lines' => []];

        // The same content gives the same fingerprint, whatever has changed in the catalogue since.
        $shape = [$mode];
        foreach ($rows as $r) {
            $num = static fn (string $v) => ImportService::number($v) ?? $v;
            $shape[] = [mb_strtolower($r['article']), $num($r['quantity']), $num($r['price']), $num($r['discount']), $num($r['tax_rate']), $r['tax_label'],
                mb_strtolower($r['customer']), self::PAYMENTS[self::word($r['payment'])] ?? $r['payment'], self::date($r['date']) ?? $r['date']];
        }
        $sale['hash'] = hash('sha256', (string)json_encode($shape));

        if ($done = $this->imported($tenant, $ref)) {
            $sale['status'] = 'exists';
            $sale['invoice_id'] = (int)$done['invoice_id'];
            $sale['invoice_no'] = (string)($done['invoice_no'] ?? '');
            $sale['total'] = $done['total'] !== null ? (float)$done['total'] : null;
            $sale['messages'][] = $done['invoice_no'] !== null ? "Already imported as {$done['invoice_no']}. Nothing is changed."
                : 'Already imported; that invoice has since been removed. Use a new reference to enter the sale again.';
            if (!hash_equals((string)$done['content_hash'], $sale['hash'])) {
                $sale['status'] = 'error';
                $sale['messages'][] = 'This file gives different details for the same reference, so it is not imported. Use a new reference for a different sale.';
            }
            foreach ($rows as $r) {
                $sale['lines'][] = ['line' => $r['line'], 'article' => $r['article'], 'name' => '', 'qty' => $r['quantity'], 'price' => $r['price'], 'messages' => []];
            }
            return $sale;
        }

        if (count($rows) > self::MAX_SALE_LINES) {
            $sale['messages'][] = 'A sale can have at most ' . self::MAX_SALE_LINES . ' lines.';
        }
        // Customer, payment type and date belong to the sale: a blank takes the value given on another line.
        $head = [];
        foreach (['customer' => 'customer', 'payment' => 'payment type', 'date' => 'date'] as $f => $label) {
            $values = array_values(array_unique(array_filter(array_map(static fn ($r) => mb_strtolower((string)$r[$f]), $rows), static fn ($v) => $v !== '')));
            if (count($values) > 1) {
                $sale['messages'][] = "The lines of this sale give different values for the {$label}.";
            }
            $head[$f] = $values[0] ?? '';
        }
        $pay = self::PAYMENTS[self::word($head['payment'])] ?? null;
        if ($pay === null) {
            $sale['messages'][] = "Unknown payment type '{$head['payment']}'. Use cash, card, cheque, bank transfer, voucher, mobile money or other.";
        }
        $date = $head['date'] === '' ? date('Y-m-d') : self::date($head['date']);
        if ($date === null) {
            $sale['messages'][] = 'The date must be written as YYYY-MM-DD or DD/MM/YYYY.';
        } elseif ($date > date('Y-m-d')) {
            $sale['messages'][] = 'The date is in the future.';
        } elseif ($lock = PeriodLockService::guard($this->conn, $tenant, $date)) {
            $sale['messages'][] = $lock;
        }
        $party = 'walkin';
        if ($head['customer'] !== '' && $head['customer'] !== mb_strtolower(CashSaleService::WALK_IN)) {
            $party = $this->customer($tenant, $head['customer']);
            if (!is_array($party)) {
                $sale['messages'][] = (string)$party;
            }
        }

        $post = ['item_name' => [], 'item_desc' => [], 'item_qty' => [], 'item_price' => [], 'item_discount_pct' => [], 'item_tax_rate' => [], 'item_tax_label' => [], 'product_id' => []];
        $calcRows = [];
        $takes = [];
        foreach ($rows as $r) {
            $bad = [];
            $product = $r['article'] === '' ? 'The article (product code or barcode) is missing.' : $this->product($tenant, $r['article']);
            if (!is_array($product)) {
                $bad[] = $product;
            }
            $amount = static function (string $text, string $label, float $min, float $max) use (&$bad): ?float {
                $n = ImportService::number($text);
                if ($n === null || $n < $min || $n > $max || abs(round($n, 2) - $n) > 1e-9) {
                    $bad[] = "The {$label} must be a number from {$min} to {$max} with at most 2 decimals.";
                    return null;
                }
                return round($n, 2);
            };
            $qty = $amount($r['quantity'], 'quantity', 0.01, 1000000);
            $price = $amount($r['price'], 'price', 0, 99999999);
            $disc = $r['discount'] === '' ? 0.0 : $amount(rtrim($r['discount'], '% '), 'discount (%)', 0, 100);
            [$rate, $label, $why] = $this->taxFor($tenant, $mode, rtrim($r['tax_rate'], '% '), $r['tax_label']);
            if ($why !== null) {
                $bad[] = $why;
            }
            $sale['lines'][] = ['line' => $r['line'], 'article' => $r['article'], 'name' => is_array($product) ? $product['name'] : '',
                'qty' => $r['quantity'], 'price' => $r['price'], 'messages' => $bad];
            if (!$bad && is_array($product)) {
                $post['item_name'][] = $product['name'];
                $post['item_desc'][] = '';
                $post['item_qty'][] = $qty;
                $post['item_price'][] = $price;
                $post['item_discount_pct'][] = $disc;
                $post['item_tax_rate'][] = $rate;
                $post['item_tax_label'][] = $label;
                $post['product_id'][] = (int)$product['id'];
                $calcRows[] = ['qty' => $qty, 'price' => $price, 'discount_pct' => $disc, 'tax_rate' => $rate];
                $takes[(int)$product['id']] = ($takes[(int)$product['id']] ?? 0.0) + $qty;
            }
        }

        if (!$sale['messages'] && count($calcRows) === count($rows)) {
            $t = InvoiceService::computeTotals($calcRows, $mode, 0.0);
            if (isset($t['error'])) {
                $sale['messages'][] = $t['error'];
            } elseif ($t['total'] <= 0) {
                $sale['messages'][] = 'The sale comes to nothing.';
            } else {
                $sale['total'] = $t['total'];
                $after = $need;
                foreach ($takes as $pid => $q) {
                    $after[$pid] = ($after[$pid] ?? 0.0) + $q;
                }
                if (is_array($party) && ($over = (new CreditControlService($this->conn, $this->settings))->check((int)$party['id'], (string)$party['name'], (float)$t['total'], 0, false))) {
                    $sale['messages'][] = $over;
                } elseif ($short = (new InventoryAccountingService($this->conn, $this->settings))->checkAvailable($after)) {
                    $sale['messages'][] = $short;
                } else {
                    $need = $after;
                }
                $sale['post'] = $post + [
                    'party_id' => is_array($party) ? (string)$party['id'] : 'walkin', 'invoice_date' => $date, 'due_date' => $date, 'status' => 'unpaid',
                    'tax_type' => $mode, 'discount' => '0', 'subtotal' => $t['subtotal'], 'tax_amount' => $t['tax'], 'total' => $t['total'],
                    'fiscal_payment_type' => $pay, 'notes' => self::note($ref),
                ];
            }
        }
        if ($sale['messages'] || array_filter(array_column($sale['lines'], 'messages'))) {
            $sale['status'] = 'error';
        }
        return $sale;
    }

    /** Post one checked sale through the invoice service. */
    private function post(int $tenant, array $sale, array $post): array
    {
        $fail = static function (string $m) use ($sale): array {
            $sale['status'] = 'failed';
            $sale['messages'][] = $m;
            return $sale;
        };
        if ($post['party_id'] === 'walkin') {
            $walkIn = (new CashSaleService($this->conn, $this->settings))->walkInId($tenant);
            if (is_string($walkIn)) {
                return $fail($walkIn);
            }
            $post['party_id'] = (string)$walkIn;
        }
        // The reference is taken before anything is posted.
        $hash = (string)($sale['hash'] ?? '');
        $uid = (int)$this->settings->userdata('id');
        $s = $this->conn->prepare('INSERT INTO sales_imports (tenant_id, sale_ref, content_hash, created_by) VALUES (?, ?, ?, ?)');
        $s->bind_param('issi', $tenant, $sale['ref'], $hash, $uid);
        if (!$s->execute()) {
            return $fail('This reference could not be reserved. Check the invoice list before trying again.');
        }
        try {
            $saved = json_decode((new InvoiceService($this->conn, $this->settings))->saveInvoice($post), true);
        } catch (\Throwable $e) {
            // How far it got is not known, so the reference stays taken until the next look finds out.
            error_log('[sales-import] ' . $e->getMessage());
            return $fail('Something went wrong while posting this sale. Check the invoice list before importing the file again.');
        }
        if (($saved['status'] ?? '') !== 'success') {
            $this->release($tenant, $sale['ref']);
            return $fail(trim((string)($saved['msg'] ?? 'The invoice could not be saved.')));
        }
        $id = (int)$saved['id'];
        $this->link($tenant, $sale['ref'], $id);
        $sale['status'] = 'created';
        $sale['invoice_id'] = $id;
        $sale['invoice_no'] = (string)($this->conn->query("SELECT invoice_no FROM invoice_list WHERE id = {$id} AND tenant_id = {$tenant}")->fetch_row()[0] ?? '');
        $sale['messages'][] = trim((string)($saved['msg'] ?? ''));
        return $sale;
    }

    /**
     * What an earlier import did with this reference, or null when it is free. A reservation left behind by an
     * interrupted import is settled here: linked to the invoice it made, or given up when it made none.
     */
    private function imported(int $tenant, string $ref): ?array
    {
        $s = $this->conn->prepare('SELECT s.content_hash, s.invoice_id, i.invoice_no, i.total FROM sales_imports s
            LEFT JOIN invoice_list i ON i.id = s.invoice_id AND i.tenant_id = s.tenant_id WHERE s.tenant_id = ? AND s.sale_ref = ?');
        $s->bind_param('is', $tenant, $ref);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        if (!$row || $row['invoice_id'] !== null) {
            return $row ?: null;
        }
        $note = self::note($ref);
        $q = $this->conn->prepare('SELECT i.id, i.invoice_no, i.total FROM invoice_list i WHERE i.tenant_id = ? AND i.notes = ?
            AND NOT EXISTS (SELECT 1 FROM sales_imports x WHERE x.tenant_id = i.tenant_id AND x.invoice_id = i.id) ORDER BY i.id DESC LIMIT 1');
        $q->bind_param('is', $tenant, $note);
        $q->execute();
        if ($made = $q->get_result()->fetch_assoc()) {
            $this->link($tenant, $ref, (int)$made['id']);
            return ['content_hash' => $row['content_hash'], 'invoice_id' => $made['id'], 'invoice_no' => $made['invoice_no'], 'total' => $made['total']];
        }
        // Only an import holding the company's lock may free it; a preview just treats it as free.
        $this->release($tenant, $ref);
        return null;
    }

    private function link(int $tenant, string $ref, int $invoiceId): void
    {
        $s = $this->conn->prepare('UPDATE sales_imports SET invoice_id = ? WHERE tenant_id = ? AND sale_ref = ?');
        $s->bind_param('iis', $invoiceId, $tenant, $ref);
        $s->execute();
    }

    private function release(int $tenant, string $ref): void
    {
        // Never while another request's import is running: its reservation is not a leftover.
        $lock = 'salesimport:' . md5((string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '') . ":{$tenant}");
        $q = $this->conn->query("SELECT IS_USED_LOCK('{$lock}') IS NULL OR IS_USED_LOCK('{$lock}') = CONNECTION_ID()");
        if (!$q || (int)$q->fetch_row()[0] !== 1) {
            return;
        }
        $s = $this->conn->prepare('DELETE FROM sales_imports WHERE tenant_id = ? AND sale_ref = ? AND invoice_id IS NULL');
        $s->bind_param('is', $tenant, $ref);
        $s->execute();
    }

    private static function note(string $ref): string
    {
        return 'Imported sale ' . $ref;
    }

    private static function word(string $s): string
    {
        return preg_replace('/[^a-z]/', '', strtolower($s)) ?? '';
    }

    private static function date(string $s): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            [, $y, $mo, $d] = $m;
        } elseif (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $s, $m)) {
            [, $d, $mo, $y] = $m;
        } else {
            return null;
        }
        return checkdate((int)$mo, (int)$d, (int)$y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** By product code first, then by barcode. @return array<string,mixed>|string */
    private function product(int $tenant, string $article): array|string
    {
        foreach (['product_code', 'barcode'] as $col) {
            $s = $this->conn->prepare("SELECT id, name, status FROM product_list WHERE tenant_id = ? AND delete_flag = 0 AND `{$col}` = ? LIMIT 2");
            $s->bind_param('is', $tenant, $article);
            $s->execute();
            $found = $s->get_result()->fetch_all(MYSQLI_ASSOC);
            if (count($found) > 1) {
                return "More than one product has the barcode '{$article}'. Use the product code.";
            }
            if ($found) {
                return (int)$found[0]['status'] === 1 ? $found[0] : "The product '{$article}' is inactive.";
            }
        }
        return "No product has the code or barcode '{$article}'.";
    }

    /** By customer code, then by exact name. @return array<string,mixed>|string */
    private function customer(int $tenant, string $wanted): array|string
    {
        foreach (['party_code', 'name'] as $col) {
            $s = $this->conn->prepare("SELECT id, name FROM party_list WHERE tenant_id = ? AND delete_flag = 0 AND type = 'customer' AND `{$col}` = ? LIMIT 2");
            $s->bind_param('is', $tenant, $wanted);
            $s->execute();
            $found = $s->get_result()->fetch_all(MYSQLI_ASSOC);
            if (count($found) > 1) {
                return "More than one customer is called '{$wanted}'. Use the customer code.";
            }
            if ($found) {
                return $found[0];
            }
        }
        return "No customer has the code or name '{$wanted}'. Add the customer first, or leave the column empty for a walk-in sale.";
    }

    /**
     * The rate and FRCS label of a line. A blank rate takes the label's rate, or the company's default sales tax.
     *
     * @return array{0:float,1:string,2:?string} rate, label, problem
     */
    private function taxFor(int $tenant, string $mode, string $rateText, string $label): array
    {
        $fiscal = new FiscalisationService($this->conn);
        $signing = Features::vms() && $fiscal->enabled($tenant);
        $rate = null;
        if ($rateText !== '') {
            $rate = ImportService::number($rateText);
            if ($rate === null || $rate < 0 || $rate > 100 || abs(round($rate, 2) - $rate) > 1e-9) {
                return [0.0, '', 'The tax rate must be a percentage from 0 to 100.'];
            }
        }
        if (!$signing) {
            $label = '';
        }
        if ($mode === 'none') {
            $rate = 0.0;
        } elseif ($rate === null && $label !== '') {
            $known = $fiscal->taxRates($tenant);
            if (!$known) {
                $fiscal->refreshTaxRates($tenant);
                $known = $fiscal->taxRates($tenant);
            }
            if (!isset($known[$label])) {
                return [0.0, '', "'{$label}' is not an FRCS tax label."];
            }
            $rate = (float)$known[$label]['rate'];
        } elseif ($rate === null) {
            $q = $this->conn->query("SELECT rate, " . (Features::vms() ? 'fiscal_label' : "'' AS fiscal_label") . " FROM tax_codes WHERE tenant_id = {$tenant}
                AND delete_flag = 0 AND is_default = 1 AND applies_to <> 'purchase' ORDER BY id LIMIT 1");
            $def = $q ? $q->fetch_assoc() : null;
            if (!$def) {
                return [0.0, '', 'Give the tax rate: the company has no default sales tax.'];
            }
            $rate = round((float)$def['rate'], 2);
            if ($signing) {
                $label = (string)$def['fiscal_label'];
            }
        }
        if ($signing) {
            $resolved = $fiscal->labelForRate($tenant, (float)$rate, $label);
            if (is_array($resolved)) {
                return [(float)$rate, '', $resolved['error']];
            }
            $label = $resolved;
        }
        return [(float)$rate, $label, null];
    }
}
