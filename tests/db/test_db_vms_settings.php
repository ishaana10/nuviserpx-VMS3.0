<?php
// Saving the VMS connection, and nothing changing while the feature is off.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
use App\Services\VmsSettingsService;
use App\Support\Crypto;
[$c, $f, $inv] = vms_world();
$s = new VmsSettingsService($c);
$first = $s->get(1);
check('blank PAC, password and certificate keep what is stored', $s->save(1, ['enabled' => '1']) === null && Crypto::decrypt($s->get(1)['pac_enc']) === 'AB12CD' && $s->get(1)['pfx_enc'] === $first['pfx_enc']);
check('a wrong password is refused and nothing changes', $s->save(1, ['enabled' => '1', 'pfx_password' => 'nope'], vms_pfx()) !== null && $s->get(1)['pfx_enc'] === $first['pfx_enc']);
check('a file that is not a certificate is refused', $s->save(1, ['pfx_password' => 'x'], 'garbage') !== null);
check('a PAC with other characters is refused', $s->save(1, ['pac' => "AB\r\nX: y"]) !== null);
foreach (['http://vsdc.sandbox.vms.frcs.org.fj', 'https://evil.example', 'https://frcs.org.fj.evil.example', 'https://u@vsdc.vms.frcs.org.fj', 'https://vsdc.vms.frcs.org.fj?x=1'] as $u) {
    check("address refused: $u", $s->save(1, ['vsdc_url' => $u]) !== null);
}
check('production needs an address', $s->save(1, ['environment' => 'production']) !== null);
check('switching on without certificate and PAC is refused', $s->save(2, ['enabled' => '1']) !== null && $s->get(2) === null);
check('another company gets no client', is_string($s->client(2)));
check('an unreadable authority certificate is refused', @$s->save(1, ['enabled' => '1'], null, 'junk') !== null);
openssl_pkcs12_read(vms_pfx(), $p, 'secret');
openssl_x509_export($p['cert'], $pem);
$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
check('a DER authority certificate is stored as PEM', $s->save(1, ['enabled' => '1'], null, $der) === null && str_starts_with($s->get(1)['ca_pem'], '-----BEGIN CERTIFICATE-----'));
check('an expired certificate is refused', $s->save(1, ['enabled' => '1', 'pfx_password' => 'secret'], vms_pfx('secret', 0)) !== null || strtotime($s->get(1)['cert_expires_at']) > time());
check('switched off in settings: not enabled', $s->save(1, []) === null && !(new FiscalisationService($c))->enabled(1));

// Off in settings, or off on the server: invoices behave as before.
foreach (['settings off' => '1', 'server off' => ''] as $name => $env) {
    if ($env === '') { putenv('VMS_ENABLED'); $s->save(1, ['enabled' => '1']); } else { putenv('VMS_ENABLED=1'); $s->save(1, []); }
    $f->calls = [];
    $r = vms_invoice($inv, [['a', 1, 10, 15]]); $i = (int)$r['id'];
    $e = vms_invoice($inv, [['a', 2, 10, 15]], ['id' => (string)$i]);
    $pdf = $inv->pdf($i);
    $x = json_decode($inv->cancel($i), true); $del = json_decode($inv->deleteInvoice($i), true);
    check("$name: create, edit, PDF, cancel and delete work, nothing sent or recorded", $r['status'] === 'success' && trim($r['msg']) === 'Invoice created successfully.' && !isset($r['fiscal'])
        && $e['status'] === 'success' && $pdf !== null && $x['status'] === 'success' && !str_contains($x['msg'], 'FRCS') && $del['status'] === 'success'
        && !$f->calls && !vms_docs($c, 'invoice', $i));
}
nv_done();
