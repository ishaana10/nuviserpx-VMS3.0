<?php
/**
 * Two-factor sign-in actions for a signed-in staff user: set up, turn off and new backup codes on their own account,
 * and reset or exemption of someone else's. The second step of signing in is in Login.php. POST with the token only.
 */
require_once('../config.php');

use App\Services\AuthThrottleService;
use App\Services\TwoFactorService;

header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit((string)json_encode(['status' => 'failed', 'msg' => 'This action must be sent as a POST request.']));
}
$_settings->require_login();
$_settings->require_csrf();

$reply = function (bool $ok, string $msg, array $more = []): never {
    exit((string)json_encode(['status' => $ok ? 'success' : 'failed', 'msg' => $msg] + $more));
};
$text = fn(string $k): string => is_string($_POST[$k] ?? null) ? substr($_POST[$k], 0, 200) : '';

try {
    $tfa = new TwoFactorService($conn);
    $me = (int)$_settings->userdata('id');
    $account = $conn->query("SELECT username, password, tenant_id FROM users WHERE id = {$me}")->fetch_assoc();
    if (!$account) {
        $reply(false, 'Please sign in again.');
    }
    $passwordOk = fn(): bool => password_verify($text('password'), (string)$account['password']);
    /** Stops the request unless $check passes, counting wrong guesses against the account. */
    $must = function (callable $check, string $wrong, bool $code = true) use ($tfa, $me, $account, $reply): void {
        $r = $tfa->attempt($me, AuthThrottleService::clientIp(), $check, $code);
        if (!empty($r['daily'])) {
            $reply(false, 'Too many wrong codes today. Try again tomorrow, or ask your administrator to reset two-factor sign-in.');
        }
        if ($r['status'] === 'locked') {
            $reply(false, 'Too many wrong attempts. Try again in ' . AuthThrottleService::waitText($r['wait']) . '.');
        }
        if ($r['status'] !== 'ok') {
            $tfa->audit((int)$account['tenant_id'], $me, 'Two-Factor Failed Check', "Wrong password or code on the two-factor page by '{$account['username']}'.");
            $reply(false, $wrong);
        }
    };
    $audit = fn(string $action, string $what) => $tfa->audit((int)$account['tenant_id'], $me, $action, "{$what} by '{$account['username']}'.");
    // Password first: a wrong one must not use up a code.
    $both = fn(): bool => $passwordOk() && $tfa->verifyCode($me, $text('code')) !== null;

    switch (strtolower((string)($_GET['f'] ?? ''))) {
        case 'start':
            if ($tfa->policy() === 'disabled') {
                $reply(false, 'Two-factor sign-in is switched off for this system.');
            }
            if ($tfa->isExempt($me)) {
                $reply(false, 'This login is exempt from two-factor sign-in.');
            }
            if ($tfa->isEnrolled($me)) {
                $reply(false, 'Two-factor sign-in is already on.');
            }
            if (!\App\Support\Crypto::hasAppKey()) {
                $reply(false, 'Two-factor sign-in cannot be set up until APP_KEY is set on the server. Ask your administrator.');
            }
            $must($passwordOk, 'Your password is not right.', false);
            $secret = (string)TwoFactorService::setupSecret($me, true);
            $reply(true, '', TwoFactorService::setupView($secret, (string)$account['username'], (string)$_settings->info('name')));
        case 'confirm':
            $secret = TwoFactorService::setupSecret($me);
            if (!\App\Support\Crypto::hasAppKey()) {
                $reply(false, 'Two-factor sign-in cannot be set up until APP_KEY is set on the server. Ask your administrator.');
            }
            if ($secret === null || $tfa->policy() === 'disabled' || $tfa->isExempt($me) || $tfa->isEnrolled($me)) {
                $reply(false, 'Start the set-up again.');
            }
            $codes = null;
            $must(function () use ($tfa, $me, $secret, $text, &$codes) {
                $codes = $tfa->enrol($me, $secret, $text('code'));
                return $codes !== null;
            }, 'That code is not right. Check the time on your phone and try the next code.');
            unset($_SESSION['2fa_setup']);
            $audit('Two-Factor Enabled', 'Two-factor sign-in set up');
            $reply(true, 'Two-factor sign-in is on.', ['backup_codes' => $codes]);
        case 'disable':
            if ($tfa->isMandatory($me)) {
                $reply(false, 'Two-factor sign-in is required for your account, so it cannot be turned off.');
            }
            $must($both, 'Your password or code is not right.', $passwordOk());
            $tfa->disable($me);
            $audit('Two-Factor Disabled', 'Two-factor sign-in turned off');
            $reply(true, 'Two-factor sign-in is off.');
        case 'regenerate':
            $codes = null;
            // Inside the account lock, so two requests cannot leave two sets of codes working.
            $must(function () use ($both, $tfa, $me, &$codes) {
                if (!$both()) {
                    return false;
                }
                $codes = $tfa->regenerateBackupCodes($me);
                return true;
            }, 'Your password or code is not right.', $passwordOk());
            $audit('Two-Factor Backup Codes Regenerated', 'New backup codes made');
            $reply(true, 'Your old backup codes no longer work.', ['backup_codes' => $codes]);
        case 'reset':
            $r = $tfa->adminReset($me, $_settings->get_user_role()['permissions'], \App\Support\Input::int($_POST['id'] ?? 0));
            $reply($r['ok'], $r['msg']);
        case 'exempt':
            $r = $tfa->setExempt($me, \App\Support\Input::int($_POST['id'] ?? 0), \App\Support\Input::int($_POST['exempt'] ?? 0) === 1);
            $reply($r['ok'], $r['msg']);
        default:
            $reply(false, 'Unknown action.');
    }
} catch (\RuntimeException $e) {
    error_log('[two-factor] ' . $e->getMessage());
    $reply(false, 'Something went wrong on the server. Please try again.');
}
