<?php
// The real cURL path of VsdcClient against a local mutual-TLS V-SDC: client certificate, PAC, server verification,
// dropped and timed-out answers. Certificates are made in a temporary directory.
require __DIR__ . '/_vms.php';
use App\Services\VsdcClient;
use App\Services\VmsSettingsService;
use App\Services\FiscalisationService;
putenv('NO_PROXY=localhost,127.0.0.1'); putenv('no_proxy=localhost,127.0.0.1');
[$c, , $inv] = vms_world();
$dir = sys_get_temp_dir() . '/nvtls_' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents("$dir/ssl.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[srv]\nsubjectAltName=DNS:localhost\nextendedKeyUsage=serverAuth\n[cli]\nextendedKeyUsage=clientAuth\n");
$make = function (string $cn, string $ext, ?array $ca, int $days = 30) use ($dir) {
    $o = ['config' => "$dir/ssl.cnf", 'digest_alg' => 'sha256', 'x509_extensions' => $ext];
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $crt = openssl_csr_sign(openssl_csr_new(['CN' => $cn], $k, $o), $ca[0] ?? null, $ca[1] ?? $k, $days, $o, random_int(1, 1 << 30));
    openssl_x509_export($crt, $pem); openssl_pkey_export($k, $key);
    return [$crt, $k, $pem, $key];
};
$ca = $make('Fake FRCS CA', 'ca', null); $srv = $make('localhost', 'srv', $ca); $cli = $make('Taxpayer One', 'cli', $ca);
$otherCa = $make('Someone Else CA', 'ca', null); $stranger = $make('Stranger', 'cli', $otherCa);
file_put_contents("$dir/ca.pem", $ca[2]); file_put_contents("$dir/server.pem", $srv[2]); file_put_contents("$dir/server.key", $srv[3]);
openssl_pkcs12_export($cli[0], $pfx, $cli[1], 'secret', ['extracerts' => [$ca[0]]]);
$open = VmsSettingsService::openPfx($pfx, 'secret');
check('the PFX opens with its chain and name', isset($open['cert']) && $open['subject'] === 'Taxpayer One' && substr_count($open['cert'], 'BEGIN CERT') === 2);
$proc = proc_open([PHP_BINARY, __DIR__ . '/_fake_vsdc.php', $dir], [1 => ['file', "$dir/out", 'w'], 2 => ['file', "$dir/err", 'w']], $pipes);
register_shutdown_function(function () use ($proc, $dir) { proc_terminate($proc); array_map('unlink', glob("$dir/*")); rmdir($dir); });
for ($i = 0; $i < 100 && !@file_get_contents("$dir/port"); $i++) usleep(100000);
$url = 'https://localhost:' . file_get_contents("$dir/port");
$client = new VsdcClient($url, $open['cert'], $open['key'], 'AB12CD', $ca[2]);
$body = ['cashier' => 'x', 'items' => [['totalAmount' => 115.0]]];
$log = fn () => array_map(fn ($l) => json_decode($l, true), file("$dir/log", FILE_IGNORE_NEW_LINES) ?: []);

$s = $client->status();
check('status over mutual TLS (' . $s['message'] . ')', $s['ok'] && ($s['data']['uid'] ?? '') === 'FAKE');
$r = $client->createInvoice($body, 'rid1');
$last = $log()[1] ?? [];
check('POST carries the client certificate, PAC, RequestId and JSON numbers', $r['ok'] && $last['client'] === 'Taxpayer One' && str_contains($last['head'], 'PAC: AB12CD') && str_contains($last['head'], 'RequestId: rid1') && str_contains($last['body'], '"totalAmount":115.0'));
check('lookup finds it', ($client->lookup('rid1')['data']['invoiceNumber'] ?? '') === 'SDC-TLS-1');
$n = $client->lookup('nothing');
check('lookup of an unknown id is ok and empty', $n['ok'] && $n['data'] === []);
file_put_contents("$dir/mode", 'drop');
$r = $client->createInvoice($body, 'rid2');
check('a dropped answer is uncertain', !$r['ok'] && $r['uncertain']);
file_put_contents("$dir/mode", 'badbody');
$r = $client->createInvoice($body, 'rid3');
check('a 200 without a fiscal number is uncertain', !$r['ok'] && $r['uncertain']);
file_put_contents("$dir/mode", 'ok');

$r = (new VsdcClient($url, $open['cert'], $open['key'], 'AB12CD'))->createInvoice($body, 'rid4');
check('an untrusted server is refused and certainly not signed', !$r['ok'] && !$r['uncertain']);
$r = (new VsdcClient(str_replace('localhost', '127.0.0.1', $url), $open['cert'], $open['key'], 'AB12CD', $ca[2]))->status();
check('a server name that does not match the certificate is refused', !$r['ok']);
$count = count($log());
$r = (new VsdcClient($url, $stranger[2], $stranger[3], 'AB12CD', $ca[2]))->createInvoice($body, 'rid5');
check('a client certificate FRCS did not issue fails with a message (uncertain=' . var_export($r['uncertain'], true) . ')', !$r['ok'] && $r['message'] !== '' && count($log()) === $count);
$r = (new VsdcClient($url, 'not a certificate', 'no key', 'AB12CD', $ca[2]))->createInvoice($body, 'rid6');
check('a broken certificate is certainly not signed', !$r['ok'] && !$r['uncertain']);

// Whole flow over real TLS: the service uses a client that talks to the fake server.
$real = new VsdcClient($url, $open['cert'], $open['key'], 'AB12CD', $ca[2]);
$curl = new ReflectionMethod($real, 'curl');
FiscalisationService::$transport = fn ($m, $u, $h, $b) => $curl->invoke($real, $m, $url . parse_url($u, PHP_URL_PATH), $h, $b);
$fs = new FiscalisationService($c);
foreach (['drop' => 'dropped answer', 'slow' => 'real 30s timeout'] as $mode => $name) {
    file_put_contents("$dir/mode", $mode);
    $posts = fn () => count(array_filter($log(), fn ($l) => $l['method'] === 'POST'));
    $before = $posts();
    $t = microtime(true);
    $r = vms_invoice($inv, [['x', 1, 100, 15]]); $i = (int)$r['id'];
    $doc = vms_docs($c, 'invoice', $i)[0];
    check("$name: invoice is pending after " . round(microtime(true) - $t) . 's', $doc['status'] === 'pending');
    file_put_contents("$dir/mode", 'ok');
    if ($mode === 'slow') sleep(3);
    $x = $fs->retry(1, (int)$doc['id']);
    check("$name: lookup signs it with a single POST", $x['status'] === 'signed' && $posts() === $before + 1);
}
nv_done();
