<?php
/**
 * Lock-out recovery: clear one user's two-factor sign-in from the server's command line.
 *
 *   php bin/reset-2fa.php <username>
 *
 * Their authenticator and backup codes stop working. If the policy requires two-factor sign-in for them, they set it
 * up again at their next sign-in. An exemption is not changed.
 */
require __DIR__ . '/_common.php';

use App\Services\TwoFactorService;

$username = trim((string)($argv[1] ?? ''));
if ($username === '' || count($argv) !== 2) { nv_fail('Usage: php bin/reset-2fa.php <username>', 2); }

mysqli_report(MYSQLI_REPORT_OFF);
$hp = \App\Support\BackupPlan::hostPort(DB_SERVER);
$c = @new mysqli($hp['host'], DB_USERNAME, DB_PASSWORD, DB_NAME, $hp['port']);
if ($c->connect_error) { nv_fail('Cannot connect to the database: ' . $c->connect_error); }
$c->set_charset('utf8mb4');

$q = $c->prepare("SELECT id, tenant_id, username FROM users WHERE username = ?");
$q->bind_param('s', $username);
$q->execute();
$found = $q->get_result()->fetch_all(MYSQLI_ASSOC);
if (count($found) !== 1) { nv_fail(count($found) === 0 ? "There is no user called '$username'." : "More than one user is called '$username'; nothing was changed."); }
$user = $found[0];

try {
    $tfa = new TwoFactorService($c);
    $was = $tfa->isEnrolled((int)$user['id']);
    $tfa->disable((int)$user['id']);
    $tfa->audit((int)$user['tenant_id'], null, 'Two-Factor Reset', "Two-factor sign-in reset from the command line for '{$user['username']}' (#{$user['id']}).");
} catch (\RuntimeException $e) {
    nv_fail($e->getMessage() . ' Have the database updates been applied (php bin/migrate.php)?');
}
nv_say($was ? "Two-factor sign-in has been reset for '{$user['username']}'." : "'{$user['username']}' had not set up two-factor sign-in; their wrong-code count was cleared.");
