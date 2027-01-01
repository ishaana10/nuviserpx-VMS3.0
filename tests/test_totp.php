<?php
// TOTP (RFC 6238, SHA1) against the RFC's own vectors, base32 (RFC 4648), the +-1 step window and the QR picture.
$root = dirname(__DIR__);
if (is_file("$root/src/Support/Totp.php")) { require_once "$root/src/Support/Totp.php"; }
use App\Support\Totp;
$fail = 0;
function check($n, $c) { global $fail; echo ($c ? 'PASS' : 'FAIL') . " - $n\n"; if (!$c) { $fail++; } }
if (!class_exists(Totp::class)) { check('App\Support\Totp exists', false); exit(1); }

$key = '12345678901234567890';
foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $t => $want) {
    check("RFC 6238 SHA1 vector at $t", Totp::code($key, intdiv($t, 30), 8) === $want);
}
check('6 digits by default', Totp::code($key, 1) === '287082');

foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $b32) {
    check("base32 of '$plain'", Totp::base32Encode((string)$plain) === $b32 && Totp::base32Decode($b32) === (string)$plain);
}
check('base32 decode accepts lower case and spaces', Totp::base32Decode('mzxw 6ytb oi') === 'foobar');

$s = Totp::newSecret();
check('a new secret is 160 bits in base32', preg_match('/^[A-Z2-7]{32}$/', $s) === 1 && strlen(Totp::base32Decode($s)) === 20);
check('secrets differ', $s !== Totp::newSecret());

$now = 1111111111; $step = intdiv($now, 30); $b32 = Totp::base32Encode($key);
check('current step accepted', Totp::matchStep($b32, Totp::code($key, $step), $now) === $step);
check('one step behind accepted', Totp::matchStep($b32, Totp::code($key, $step - 1), $now) === $step - 1);
check('one step ahead accepted', Totp::matchStep($b32, Totp::code($key, $step + 1), $now) === $step + 1);
check('two steps behind refused', Totp::matchStep($b32, Totp::code($key, $step - 2), $now) === null);
check('two steps ahead refused', Totp::matchStep($b32, Totp::code($key, $step + 2), $now) === null);
check('spaces in a typed code are fine', Totp::matchStep($b32, '050 471', $now) === $step);
foreach (['', '12345', '1234567', 'abcdef', "050471\n9"] as $bad) {
    check('malformed code refused: ' . json_encode($bad), Totp::matchStep($b32, $bad, $now) === null);
}
check('an empty secret matches nothing', Totp::matchStep('', Totp::code('', $step), $now) === null);

$uri = Totp::uri('JBSWY3DPEHPK3PXP', 'ana@kava.fj', 'Nuvis ERPX');
check('otpauth address', $uri === 'otpauth://totp/Nuvis%20ERPX:ana%40kava.fj?secret=JBSWY3DPEHPK3PXP&issuer=Nuvis%20ERPX&algorithm=SHA1&digits=6&period=30');

$src = (string)file_get_contents("$root/src/Support/Totp.php");
check('no external QR service', !preg_match('~https?://(?!www\.w3\.org/2000/svg)~', $src) && !preg_match('~curl_|file_get_contents\(~', $src));
$qr = Totp::qrDataUri($uri);
$svg = base64_decode(substr($qr, strlen('data:image/svg+xml;base64,')), true);
check('the QR code is a picture made here', str_starts_with($qr, 'data:image/svg+xml;base64,') && str_contains((string)$svg, '<svg') && substr_count((string)$svg, 'h1v1h-1z') > 100);
exit($fail ? 1 : 0);
