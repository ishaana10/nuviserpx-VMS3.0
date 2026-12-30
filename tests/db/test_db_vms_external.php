<?php
// Sales already signed by another system (a POS): the API takes their fiscal number only when the company has switched
// that on, and the ERP then never signs the sale or a refund of it. api/v1/invoices.php runs under `php -S` from a
// temporary copy whose fake FRCS logs every call; FRCS is never contacted.
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService as F;
use App\Services\VmsSettingsService as S;

[$c, $fake, $inv, $cn, $db] = vms_world();
$root = rtrim(base_app, '/');
$tmp = sys_get_temp_dir() . '/nvapi_' . bin2hex(random_bytes(4));
mkdir("$tmp/api/v1", 0700, true); mkdir("$tmp/install");
foreach (['src', 'classes', 'vendor'] as $d) symlink("$root/$d", "$tmp/$d");
foreach (['api/v1/invoices.php', 'api/v1/auth.php', 'initialize.php'] as $file) copy("$root/$file", "$tmp/$file");
foreach (glob("$root/*.php") as $p) if (!file_exists("$tmp/" . basename($p))) copy($p, "$tmp/" . basename($p));
touch("$tmp/.env"); touch("$tmp/install/installed.lock");
file_put_contents("$tmp/prepend.php", '<?php require ' . var_export("$tmp/vendor/autoload.php", true) . ';
\App\Services\FiscalisationService::$transport = function ($m, $url, $h, $b) {
    file_put_contents(' . var_export("$tmp/frcs.log", true) . ', "$m $url\n", FILE_APPEND);
    if (str_ends_with($url, "/status")) return ["status"=>200,"error"=>"","sent"=>true,"body"=>json_encode(["currentTaxRates"=>["taxCategories"=>[["categoryType"=>0,"taxRates"=>[["rate"=>15,"label"=>"A"]]]]]])];
    return ["status"=>200,"error"=>"","sent"=>true,"body"=>json_encode(["invoiceNumber"=>"SDC-API-".bin2hex(random_bytes(3)),"sdcDateTime"=>"2026-03-10T10:00:00+12:00","totalAmount"=>115])];
};');
$key = 'nvk_' . bin2hex(random_bytes(16));
$hash = hash('sha256', $key);
$c->query("INSERT INTO api_keys (tenant_id, api_key, key_hash, permissions, status) VALUES (1, 'x$hash', '$hash', '*', 1)") ||
    $c->query("INSERT INTO api_keys (tenant_id, name, api_key, key_hash, permissions) VALUES (1, 'k', 'x', '$hash', '*')");
[$h, $u, $p] = nv_db_server();
$s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s);
$env = ['DB_SERVER' => $h, 'DB_USERNAME' => $u, 'DB_PASSWORD' => $p, 'DB_NAME' => $db, 'VMS_ENABLED' => '1', 'APP_KEY' => 'vms-test-key', 'PATH' => getenv('PATH'), 'HTTPS_PROXY' => 'http://127.0.0.1:9'];
$proc = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/prepend.php", '-S', "127.0.0.1:$port", '-t', $tmp], [1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/err.log", 'w']], $pipes, $tmp, $env);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    $rm = function ($d) use (&$rm) { foreach (scandir($d) as $e) { if ($e === '.' || $e === '..') continue; $p = "$d/$e"; is_dir($p) && !is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$req = function (string $m, string $q, ?array $body = null) use ($port, $key) {
    $ch = curl_init("http://127.0.0.1:$port/api/v1/invoices.php$q");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ["X-API-Key: $key", 'Content-Type: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($out, true) ?? ['raw' => $out]];
};
$sent = fn (): int => is_file("$tmp/frcs.log") ? count(file("$tmp/frcs.log")) : 0;
$count = fn (): int => (int)$c->query('SELECT COUNT(*) FROM invoice_list')->fetch_row()[0];
$doc = fn (int $id) => vms_docs($c, 'invoice', $id)[0] ?? [];
$new = ['party_id' => 1, 'subtotal' => 100, 'tax_amount' => 15, 'total' => 115, 'items' => [['item_name' => 'POS', 'qty' => 1, 'unit_price' => 100, 'tax_rate' => 15]]];
$no = '45KNFVDE-B3M3WRO0-12';

/* ---- off by default ---- */
$n = $count();
[$code, $j] = $req('POST', '', ['fiscal_invoice_number' => $no] + $new);
check('with the setting off the field is refused and nothing is saved', $code === 400 && str_contains($j['message'] ?? '', 'Accept sales already signed') && $count() === $n && $sent() === 0);
if ($code !== 400) echo json_encode($j), "\n", file_get_contents("$tmp/err.log");

$vms = new S($c);
check('the setting is switched on', $vms->save(1, ['enabled' => '1', 'accept_external' => '1']) === null && (int)$vms->get(1)['accept_external'] === 1);
check('saving without the field leaves it on', $vms->save(1, ['enabled' => '1']) === null && (int)$vms->get(1)['accept_external'] === 1);

/* ---- validation ---- */
foreach (['SDC-1', '45KNFVDE-B3M3WRO0', '45KNFVDE-B3M3WRO0-0', 'XXXXXXXX-XXXXXXXX-1', ['x'], '45KNFVDE-B3M3WRO0-12 OR 1'] as $bad) {
    [$code] = $req('POST', '', ['fiscal_invoice_number' => $bad] + $new);
    check('refused number ' . json_encode($bad), $code === 400 && $count() === $n);
}
[$code] = $req('POST', '', ['fiscal_invoice_number' => $no, 'fiscal_time' => '2026-02-30T10:00:00'] + $new);
check('a time that does not exist is refused', $code === 400);
[$code] = $req('POST', '', ['fiscal_time' => '2026-03-10T10:00:00+12:00'] + $new);
check('a time without a number is refused', $code === 400);
[$code] = $req('POST', '', ['fiscal_invoice_number' => $no, 'status' => 'draft'] + $new);
check('a signed sale cannot be a draft', $code === 400 && $count() === $n);

/* ---- a signed sale ---- */
[$code, $j] = $req('POST', '', ['fiscal_invoice_number' => $no, 'fiscal_time' => '2026-03-10T10:00:00+12:00', 'external_ref' => 'POS-1'] + $new);
$id = (int)($j['invoice_id'] ?? 0);
check('accepted and answered as signed elsewhere', $code === 201 && ($j['fiscal']['status'] ?? '') === 'external' && ($j['fiscal']['number'] ?? '') === $no);
if ($code !== 201) echo json_encode($j), "\n", file_get_contents("$tmp/err.log");
check('recorded with its number and time', $doc($id)['status'] === 'external' && $doc($id)['sdc_invoice_number'] === $no && $doc($id)['sdc_time'] === '2026-03-10T10:00:00+12:00');
check('nothing was sent to FRCS', $sent() === 0);
$n = $count();
[$code, $j] = $req('POST', '', ['fiscal_invoice_number' => $no, 'external_ref' => 'POS-1'] + $new);
check('a repeated request returns the first invoice', $code === 200 && ($j['duplicate'] ?? false) === true && (int)$j['invoice_id'] === $id);
[$code, $j] = $req('POST', '', ['fiscal_invoice_number' => strtolower($no)] + $new);
check('the same number again is refused', $code === 409 && (int)($j['invoice_id'] ?? 0) === $id && $count() === $n);

$f = new F($c, 1, 'T');
$c->query("UPDATE invoice_list SET date_created = NOW() - INTERVAL 1 HOUR, date_updated = NULL, status = status WHERE id = $id");
$c->query("UPDATE vms_settings SET enabled_at = NOW() - INTERVAL 1 DAY WHERE tenant_id = 1");
$f->makeDue(1);
$f->retryPending(1);
check('the queue leaves it alone', $f->dueCount(1) === 0 && count($fake->posts()) === 0 && $doc($id)['status'] === 'external');
check('signing it by hand does nothing', $f->signInvoice(1, $id, true)['status'] === 'external' && $f->retry(1, (int)$doc($id)['id'])['status'] === 'external' && $f->copy(1, 'invoice', $id) === null && count($fake->posts()) === 0);
check('printing is not held', $f->outputProblem(1, 'invoice', $id) === null && $f->signedForInvoice(1, $id) === []);
$list = $c->query('SELECT * FROM invoice_list WHERE tenant_id = 1')->fetch_all(MYSQLI_ASSOC);
$filtered = fn (string $state) => array_map('intval', array_column($c->query('SELECT i.id FROM invoice_list i WHERE i.tenant_id = 1' . F::stateFilterSql($state) . ' ORDER BY i.id')->fetch_all(MYSQLI_ASSOC), 'id'));
check('the list shows it as signed elsewhere, with the number', $f->invoiceStates(1, $list)[$id] === 'external' && ($f->externalNumbers(1, [$id])[$id] ?? '') === $no);
check('the filters put it under signed elsewhere only', $filtered('external') === [$id] && $filtered('signed') === [] && $filtered('queued') === [] && $filtered('action') === []);
$c->query("INSERT INTO payment_list (tenant_id, payment_no, type, party_id, payment_date, amount, method, status) VALUES (1, 'REC-X', 'receipt', 1, CURDATE(), 115, 'cash', 'posted')");
$pay = (int)$c->insert_id;
$c->query("INSERT INTO payment_allocations (payment_id, invoice_id, amount) VALUES ($pay, $id, 115)");
check('its payment receipt names the fiscal number', str_contains(implode(' ', \App\Support\PaymentFiscalNote::forPayment($c, 1, $pay)['lines'] ?? []), $no));
$c->query("DELETE FROM payment_list WHERE id = $pay");
check('another company sees none of it', $f->externalNumbers(2, [$id]) === [] && $f->documents(2, 'invoice', $id) === []);

[$code] = $req('PATCH', "?id=$id", ['total' => 1]);
check('PATCH is 409 and changes nothing', $code === 409 && (float)$c->query("SELECT total FROM invoice_list WHERE id=$id")->fetch_row()[0] === 115.0);
[$code] = $req('DELETE', "?id=$id");
check('DELETE is 409', $code === 409 && $c->query("SELECT 1 FROM invoice_list WHERE id=$id")->num_rows === 1);
check('the invoice form cannot delete or change it', str_contains((string)$f->lockProblem(1, 'invoice', $id), 'signed by another system'));

/* ---- refunds are made where the sale was signed ---- */
$r = json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $id, 'note_date' => date('Y-m-d'), 'reason' => 'Return',
    'line_desc' => ['POS'], 'line_qty' => [1], 'line_price' => [10], 'line_tax' => [15], 'line_product' => [0], 'line_return' => ['']]), true);
check('a credit note says to refund it in the other system', ($r['status'] ?? '') === 'success' && str_contains($r['msg'], "Refund $no in that system"));
check('and nothing is recorded or sent for it', vms_docs($c, 'credit_note', (int)($r['id'] ?? 0)) === [] && count($fake->posts()) === 0);

[$code, $j] = $req('POST', '', ['fiscal_invoice_number' => '45KNFVDE-B3M3WRO0-13'] + $new); $x = (int)($j['invoice_id'] ?? 0);
$r = json_decode($inv->cancel($x), true);
check('cancelling says to refund it in the other system', ($r['status'] ?? '') === 'success' && str_contains($r['msg'], 'Refund 45KNFVDE-B3M3WRO0-13 in that system'));
check('and no refund is signed', count(vms_docs($c, 'invoice', $x)) === 1 && $doc($x)['status'] === 'external' && count($fake->posts()) === 0);
check('the cancelled sale still cannot be deleted', json_decode($inv->deleteInvoice($x), true)['status'] === 'failed');

/* ---- drafts ---- */
[$code, $j] = $req('POST', '', ['status' => 'draft'] + $new); $d = (int)($j['invoice_id'] ?? 0);
[$code] = $req('PATCH', "?id=$d", ['notes' => 'x', 'fiscal_invoice_number' => '45KNFVDE-B3M3WRO0-14']);
check('the number is only taken when the draft is released', $code === 409 && !$doc($d));
[$code] = $req('PATCH', "?id=$d", ['status' => 'unpaid', 'fiscal_invoice_number' => $no]);
check('releasing with a used number is refused and it stays a draft', $code === 409 && !$doc($d) && $c->query("SELECT status FROM invoice_list WHERE id=$d")->fetch_row()[0] === 'draft');
$before = $sent();
[$code] = $req('PATCH', "?id=$d", ['status' => 'unpaid', 'fiscal_invoice_number' => '45KNFVDE-B3M3WRO0-14']);
check('releasing with its number records it and signs nothing', $code === 200 && $doc($d)['status'] === 'external' && $sent() === $before);
[$code] = $req('PATCH', "?id=$d", ['status' => 'unpaid', 'fiscal_invoice_number' => '45KNFVDE-B3M3WRO0-15']);
check('it cannot be given a second number', $code === 409 && count(vms_docs($c, 'invoice', $d)) === 1);

/* ---- sales without a number are still signed ---- */
[$code, $j] = $req('POST', '', $new); $e = (int)($j['invoice_id'] ?? 0);
check('a sale with no number is signed by the ERP', $code === 201 && ($j['fiscal']['status'] ?? '') === 'signed' && $doc($e)['status'] === 'signed');
[$code] = $req('PATCH', "?id=$e", ['status' => 'unpaid', 'fiscal_invoice_number' => '45KNFVDE-B3M3WRO0-16']);
check('and cannot then be marked as signed elsewhere', $code === 409 && $doc($e)['status'] === 'signed');
nv_done();
