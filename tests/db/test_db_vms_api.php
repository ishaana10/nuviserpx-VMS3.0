<?php
// The API routes with signing on: create signs, a signed invoice cannot be changed or deleted. The real api/v1/invoices.php
// runs under `php -S` from a temporary copy; a prepended file replaces the network so FRCS is never contacted.
require __DIR__ . '/_vms.php';
[$c, $f, , , $db] = vms_world();
$root = rtrim(base_app, '/');
$tmp = sys_get_temp_dir() . '/nvapi_' . bin2hex(random_bytes(4));
mkdir("$tmp/api/v1", 0700, true); mkdir("$tmp/install");
foreach (['src', 'classes', 'vendor'] as $d) symlink("$root/$d", "$tmp/$d");
foreach (['api/v1/invoices.php', 'api/v1/auth.php', 'initialize.php'] as $file) copy("$root/$file", "$tmp/$file");
foreach (glob("$root/*.php") as $p) if (!file_exists("$tmp/" . basename($p))) copy($p, "$tmp/" . basename($p));
touch("$tmp/.env"); touch("$tmp/install/installed.lock");
file_put_contents("$tmp/prepend.php", '<?php require ' . var_export("$tmp/vendor/autoload.php", true) . ';
\App\Services\FiscalisationService::$transport = function ($m, $url, $h, $b) {
    if (str_ends_with($url, "/status")) return ["status"=>200,"error"=>"","sent"=>true,"body"=>json_encode(["currentTaxRates"=>["taxCategories"=>[["categoryType"=>0,"taxRates"=>[["rate"=>15,"label"=>"A"]]]]]])];
    return ["status"=>200,"error"=>"","sent"=>true,"body"=>json_encode(["invoiceNumber"=>"SDC-API-".bin2hex(random_bytes(3)),"sdcDateTime"=>"2026-03-10T10:00:00+12:00","totalAmount"=>1])];
};');
$key = 'nvk_' . bin2hex(random_bytes(16));
$hash = hash('sha256', $key);
$c->query("INSERT INTO api_keys (tenant_id, api_key, key_hash, permissions, status) VALUES (1, 'x$hash', '$hash', '*', 1)") ||
    $c->query("INSERT INTO api_keys (tenant_id, name, api_key, key_hash, permissions) VALUES (1, 'k', 'x', '$hash', '*')");
check('API key created', $c->affected_rows === 1);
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
$new = ['party_id' => 1, 'subtotal' => 100, 'tax_amount' => 15, 'total' => 115, 'items' => [['item_name' => 'API', 'qty' => 1, 'unit_price' => 100, 'tax_rate' => 15]]];
[$code, $j] = $req('POST', '', $new); $id = (int)($j['invoice_id'] ?? 0);
check('POST creates and signs', $code === 201 && ($j['fiscal']['status'] ?? '') === 'signed');
if ($code !== 201) echo json_encode($j), "\n", file_get_contents("$tmp/err.log");
[$code] = $req('PATCH', "?id=$id", ['total' => 1]);
$bad = $new; $bad['tax_amount'] = 13; $bad['total'] = 113; $bad['items'][0]['tax_rate'] = 13;
$before = (int)$c->query('SELECT COUNT(*) FROM invoice_list')->fetch_row()[0];
[$code2, $j2] = $req('POST', '', $bad);
check('POST at a tax rate FRCS has not sent is refused and saves nothing: ' . ($j2['message'] ?? ''), $code2 === 400 && (int)$c->query('SELECT COUNT(*) FROM invoice_list')->fetch_row()[0] === $before);
check('PATCH of a signed invoice is 409 and changes nothing', $code === 409 && (float)$c->query("SELECT total FROM invoice_list WHERE id=$id")->fetch_row()[0] === 115.0);
[$code] = $req('DELETE', "?id=$id");
check('DELETE of a signed invoice is 409', $code === 409 && $c->query("SELECT 1 FROM invoice_list WHERE id=$id")->num_rows === 1);
[$code, $j] = $req('POST', '', ['status' => 'draft'] + $new); $d = (int)($j['invoice_id'] ?? 0);
check('POST of a draft is not signed', $code === 201 && !isset($j['fiscal']) && !vms_docs($c, 'invoice', $d));
$req('PATCH', "?id=$d", ['status' => 'unpaid']);
check('PATCH releasing the draft signs it', (vms_docs($c, 'invoice', $d)[0]['status'] ?? '') === 'signed');
[$code, $j] = $req('POST', '', ['party_id' => 1, 'total' => 50]); $n = (int)($j['invoice_id'] ?? 0);
check('POST without items is flagged as not signed', ($j['fiscal']['status'] ?? '') === 'failed');
[$code, $j] = $req('POST', '', ['total' => 200, 'subtotal' => 200] + $new); $m = (int)($j['invoice_id'] ?? 0);
check('a total that disagrees with the lines is not signed as if it matched', (vms_docs($c, 'invoice', $m)[0]['status'] ?? '') !== 'signed');
nv_done();
