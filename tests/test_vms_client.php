<?php
// Pure checks of the VMS client and helpers. No network, no database.
require dirname(__DIR__) . '/vendor/autoload.php';
use App\Services\VsdcClient;
use App\Services\FiscalisationService as F;
use App\Support\Features;
$fail = 0;
function check($n, $ok) { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " - $n\n"; if (!$ok) $fail++; }

putenv('VMS_ENABLED'); check('the feature is off by default', !Features::vms());
foreach (['0', 'true', 'yes'] as $v) { putenv("VMS_ENABLED=$v"); check("VMS_ENABLED=$v leaves it off", !Features::vms()); }
putenv('VMS_ENABLED=1'); check('VMS_ENABLED=1 turns it on', Features::vms());
check('FRCS sandbox and production addresses are allowed', VsdcClient::urlProblem('https://vsdc.sandbox.vms.frcs.org.fj') === null && VsdcClient::urlProblem('https://vsdc.vms.frcs.org.fj') === null);
foreach (['https://frcs.org.fj.evil.com', 'https://evil.com/.frcs.org.fj', 'https://evil.com#.frcs.org.fj', 'https://evil.com\\@vsdc.frcs.org.fj', 'ftp://vsdc.frcs.org.fj', ''] as $u) {
    check("refused: $u", VsdcClient::urlProblem($u) !== null);
}
$sum = fn (array $a) => round(array_sum($a), 2);
foreach ([[[10, 10, 10], 29.99], [[33.33, 33.33, 33.34], 90], [[115.0], 0.01], [[1, 2, 3], 0.0], [[19.99, 0.01], 44.67]] as [$g, $t]) {
    check('spread ' . json_encode($g) . " over $t is exact", $sum(F::spread($g, $t)) === round($t, 2));
}
$out = F::spread([1, 1, 0.001], 0.01);
check('spread of a tiny total is exact (' . json_encode($out) . ')', $sum($out) === 0.01);
mt_srand(7); $bad = 0;
for ($i = 0; $i < 5000; $i++) {
    $g = []; for ($k = mt_rand(1, 12); $k; $k--) $g[] = mt_rand(1, 100000) / 100;
    $t = round(array_sum($g) * mt_rand(1, 100) / 100, 2);
    if ($sum(F::spread($g, $t)) !== $t) $bad++;
}
check("5000 random discounted documents reconcile ($bad wrong)", $bad === 0);

$c = fn (int $s, string $b, bool $sent = true) => (new VsdcClient('https://x', '', '', 'P', '', fn () => ['status' => $s, 'body' => $b, 'error' => 'e', 'sent' => $sent]))->createInvoice(['a' => 1], 'r');
check('no answer after sending is uncertain', $c(0, '')['uncertain']);
check('nothing sent is certain', !$c(0, '', false)['uncertain']);
foreach ([500, 502, 504] as $s) check("$s is uncertain", $c($s, '')['uncertain']);
check('408 request timeout is uncertain', $c(408, '')['uncertain']);
foreach ([400, 401, 403] as $s) check("$s is a certain refusal", !$c($s, '')['uncertain']);
check('401 names the certificate and PAC', str_contains($c(401, '')['message'], 'PAC'));
check('modelState codes are kept', str_contains($c(400, '{"modelState":[{"property":"items[0]","errors":["2800"]}]}')['message'], 'items[0] 2800'));
check('200 without a number is uncertain', $c(200, '{}')['uncertain']);
exit($fail ? 1 : 0);
