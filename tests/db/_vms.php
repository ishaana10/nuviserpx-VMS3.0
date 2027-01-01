<?php
/** Shared set-up for the VMS tests: a fresh company, a fake FRCS, and the invoice / credit note services. */
require __DIR__ . '/_harness.php';
date_default_timezone_set('Pacific/Fiji');   // as the application runs

use App\Services\FiscalisationService;

class SystemSettings {
    public function active_tenant_id() { return 1; }
    public function userdata($k = '') { return ['id' => 1, 'type' => 1, 'firstname' => 'Ana', 'lastname' => 'Tester'][$k] ?? null; }
    public function is_super_admin() { return true; }
    public function log_audit(...$a) {}
    public function set_flashdata(...$a) {}
    public function base_currency($t = null) { return 'FJD'; }
    public function currency_tag() { return 'FJD'; }
    public function can_access($p) { return true; }
    public function info($k = '') { return null; }
    public function tenant_branding(...$a) { return ['name' => 'Test Co']; }
}

/** A stand-in for V-SDC. $mode: ok | lost (signs, answer never arrives) | down (never leaves) | reject | cert | http500 */
class FakeFrcs
{
    public string $mode = 'ok';
    public array $calls = [];       // [method, path, headers, body]
    public array $signed = [];      // requestId => response
    public int $signCount = 0;
    public array $rates = [['name' => 'VAT', 'categoryType' => 0, 'orderId' => 1, 'taxRates' => [['rate' => 15, 'label' => 'A']]],
                           ['name' => 'Zero', 'categoryType' => 0, 'orderId' => 2, 'taxRates' => [['rate' => 0, 'label' => 'B']]]];

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $this->calls[] = [$method, $path, $headers, $body === null ? null : json_decode($body, true)];
        $r = fn (int $s, $d, string $err = '', bool $sent = true) => ['status' => $s, 'body' => is_string($d) ? $d : json_encode($d), 'error' => $err, 'sent' => $sent];
        if ($this->mode === 'down') return $r(0, '', 'connection refused', false);
        if ($this->mode === 'cert') return $r(0, '', 'unable to get local issuer certificate', false);
        if ($path === '/api/v3/status') return $r(200, ['uid' => 'TEST', 'currentTaxRates' => ['groupId' => 1, 'taxCategories' => $this->rates]]);
        if ($method === 'GET') return $r(200, $this->signed[basename($path)] ?? 'null');
        if ($this->mode === 'reject') return $r(400, ['message' => 'Invalid request', 'modelState' => [['property' => 'items[0].labels[0]', 'errors' => ['2310']]]]);
        if ($this->mode === 'http500') return $r(500, 'oops');
        $rid = '';
        foreach ($headers as $h) if (str_starts_with($h, 'RequestId: ')) $rid = substr($h, 11);
        $n = ++$this->signCount;
        $req = json_decode((string)$body, true);
        $this->signed[$rid] = ['invoiceNumber' => "SDC-TEST-$n", 'tin' => '162586804', 'sdcDateTime' => '2026-03-10T10:00:00.000+12:00', 'totalAmount' => array_sum(array_column($req['items'], 'totalAmount'))];
        if ($this->mode === 'lost') return $r(0, '', 'Operation timed out', true);
        return $r(200, $this->signed[$rid]);
    }

    public function posts(): array { return array_values(array_filter($this->calls, fn ($c) => $c[0] === 'POST')); }
    public function lastBody(): array { $p = $this->posts(); return $p ? $p[count($p) - 1][3] : []; }
}

/** A throwaway PKCS#12. */
function vms_pfx(string $pass = 'secret', int $days = 30): string
{
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['CN' => 'Test Taxpayer'], $k, ['digest_alg' => 'sha256']);
    $crt = openssl_csr_sign($csr, null, $k, $days, ['digest_alg' => 'sha256']);
    openssl_pkcs12_export($crt, $out, $k, $pass);
    return $out;
}

/** @return array{0:mysqli,1:FakeFrcs,2:\App\Services\InvoiceService,3:\App\Services\CreditNoteService,4:string} */
function vms_world(bool $on = true): array
{
    $on ? putenv('VMS_ENABLED=1') : putenv('VMS_ENABLED');
    putenv('APP_KEY=vms-test-key');
    putenv('HTTPS_PROXY=http://127.0.0.1:9'); putenv('https_proxy=http://127.0.0.1:9');   // nothing may reach the real FRCS
    $_SESSION['userdata'] = ['id' => 1, 'type' => 1, 'login_type' => 1];
    [$c, $db] = nv_fresh_db();
    (new \App\Database\LegacySchemaCatchup($c))->run();
    $c->query("INSERT INTO users (id, firstname, lastname, username, password) VALUES (1,'A','B','u','x')");
    $c->query("DELETE FROM account_list WHERE tenant_id = 1");
    \App\Services\ChartProvisioner::provision($c, 1);
    $c->query("INSERT INTO party_list (id,tenant_id,party_code,name,email,type,tin) VALUES (1,1,'C1','Alpha','a@x.fj','customer','50-12345-0-1')");
    $fake = new FakeFrcs();
    FiscalisationService::$transport = $fake;
    $why = (new \App\Services\VmsSettingsService($c))->save(1, ['enabled' => '1', 'pfx_password' => 'secret', 'pac' => 'AB12CD'], vms_pfx());
    if ($why !== null) { check('VMS settings save: ' . $why, false); exit(1); }
    $s = new SystemSettings();
    return [$c, $fake, new \App\Services\InvoiceService($c, $s), new \App\Services\CreditNoteService($c, $s), $db];
}

/** Save an invoice through the real form path. $lines: [name, qty, price, taxRate, discountPct] */
function vms_invoice(\App\Services\InvoiceService $svc, array $lines, array $o = []): array
{
    $mode = $o['tax_type'] ?? 'exclusive';
    $disc = (float)($o['discount'] ?? 0);
    $rows = array_map(fn ($l) => ['qty' => $l[1], 'price' => $l[2], 'discount_pct' => $l[4] ?? 0, 'tax_rate' => $l[3]], $lines);
    $t = \App\Services\InvoiceService::computeTotals($rows, $mode, $disc);
    $post = $o + ['party_id' => '1', 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09', 'tax_type' => $mode, 'discount' => (string)$disc, 'status' => 'unpaid',
        'item_name' => array_column($lines, 0), 'item_desc' => array_fill(0, count($lines), ''), 'item_qty' => array_column($lines, 1), 'item_price' => array_column($lines, 2),
        'item_discount_pct' => array_map(fn ($l) => $l[4] ?? 0, $lines), 'item_tax_rate' => array_column($lines, 3),
        'subtotal' => $t['subtotal'], 'tax_amount' => $t['tax'], 'total' => $t['total']];
    return json_decode($svc->saveInvoice($post), true);
}

function vms_docs(mysqli $c, string $type, int $id): array
{
    return $c->query("SELECT * FROM fiscal_documents WHERE source_type = '$type' AND source_id = $id ORDER BY id")->fetch_all(MYSQLI_ASSOC);
}

function vms_sum(array $body): float { return round(array_sum(array_column($body['items'] ?? [], 'totalAmount')), 2); }
