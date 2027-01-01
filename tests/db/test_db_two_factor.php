<?php
/** Two-factor sign-in rules against a real database: who is prompted, single use of codes, resets and exemptions. */
require __DIR__ . '/_harness.php';
use App\Services\TwoFactorService;
use App\Support\Totp;

if (!class_exists(TwoFactorService::class)) { check('TwoFactorService exists', false); nv_done(); }
putenv('APP_KEY=service-test-key');
[$c] = nv_fresh_db();
$pw = password_hash('Right#Pass1', PASSWORD_BCRYPT);
$c->query("INSERT INTO tenants (id,tenant_code,name,status) VALUES (2,'T2','Kava Traders Ltd',1),(3,'T3','Other Ltd',1)");
$c->query("DELETE FROM users");
$adminPerms = implode(',', \App\Support\Permissions::keys());
$c->query("INSERT INTO roles (id,tenant_id,name,permissions,status) VALUES (10,2,'Renamed Boss','$adminPerms',1),(11,2,'Clerk','invoices_view',1),
 (12,2,'User manager only','users_manage,invoices_view',1),(13,2,'Books','journals_view,journals_edit',1),(14,2,'Off role','users_manage',0),(15,3,'Foreign','users_manage',1)");
// 1 super, 2 company admin, 3 clerk, 4 user manager, 5 bookkeeper, 6 inactive admin role, 7 no role, 8 other company, 9 another company's role
$rows = [[1,1,1,'null'],[2,2,2,10],[3,2,2,11],[4,2,2,12],[5,2,2,13],[6,2,2,14],[7,2,2,'null'],[8,3,2,15],[9,2,2,15]];
foreach ($rows as [$id, $t, $type, $role]) {
    $c->query("INSERT INTO users (id,tenant_id,firstname,lastname,username,password,type,role_id,status) VALUES ($id,$t,'F$id','L','u$id','$pw',$type,$role,1)");
}
$s = new TwoFactorService($c);
$policy = function (?string $v) use ($c) {
    $c->query("DELETE FROM system_info WHERE meta_field = 'sec_2fa_enforcement'");
    if ($v !== null) { $c->query("INSERT INTO system_info (meta_field, meta_value) VALUES ('sec_2fa_enforcement', '$v')"); }
};
$code = fn(string $secret, int $offset = 0) => Totp::code(Totp::base32Decode($secret), intdiv(time(), 30) + $offset);
$need = fn() => array_map(fn($id) => $s->requirement($id), [1, 2, 3]);

// ---- policy
$policy(null);
check('no setting means disabled', $s->policy() === 'disabled' && $need() === ['none', 'none', 'none']);
$policy('nonsense');
check('an unknown stored value forces nobody', $s->requirement(1) === 'none');
$policy('optional');
check('optional forces nobody', $need() === ['none', 'none', 'none']);
$policy('admins');
check('admins: super admin and company administrator must enrol, a clerk need not', $need() === ['enrol', 'enrol', 'none']);
check('admins: a company administrator is whoever holds users_manage, whatever the role is called', $s->requirement(4) === 'enrol');
check('admins: an inactive role, no role, or another company\'s role does not make one', $s->requirement(6) === 'none' && $s->requirement(7) === 'none' && $s->requirement(9) === 'none');
$policy('all');
check('all: every staff user must enrol', $need() === ['enrol', 'enrol', 'enrol']);
check('an unknown account needs nothing (there is nothing to open)', $s->requirement(999) === 'none');

// ---- enrolment and codes
$secret = Totp::newSecret();
check('a wrong first code enrols nothing', $s->enrol(3, $secret, '000000' === $code($secret) ? '111111' : '000000') === null && !$s->isEnrolled(3));
$codes = $s->enrol(3, $secret, $code($secret, -1));
check('the right first code enrols and gives ten backup codes', $s->isEnrolled(3) && is_array($codes) && count(array_unique($codes)) === 10);
$stored = (string)$c->query("SELECT secret FROM user_two_factor WHERE user_id = 3")->fetch_row()[0];
check('the secret is stored encrypted', str_starts_with($stored, 'enc:v1:') && !str_contains($stored, $secret) && \App\Support\Crypto::decrypt($stored) === $secret);
$hashes = array_column($c->query("SELECT code_hash FROM user_two_factor_codes WHERE user_id = 3")->fetch_all(MYSQLI_ASSOC), 'code_hash');
check('backup codes are stored hashed', count($hashes) === 10 && !array_intersect($hashes, $codes) && !array_intersect($hashes, array_map(fn($x) => str_replace('-', '', $x), $codes)));
check('an enrolled account cannot be enrolled over', $s->enrol(3, Totp::newSecret(), '123456') === null && $s->enrol(3, $secret, $code($secret, 1)) === null);
check('the step used to enrol cannot be used again', $s->verifyCode(3, $code($secret, -1)) === null);
$now = $code($secret);
check('a current code works once', $s->verifyCode(3, $now) === 'totp');
check('the same code is refused a second time', $s->verifyCode(3, $now) === null);
check('an older step is refused after a newer one', $s->verifyCode(3, $code($secret, -1)) === null);
check('the next step still works', $s->verifyCode(3, $code($secret, 1)) === 'totp');
check('a backup code works once, typed loosely', $s->verifyCode(3, ' ' . strtoupper(str_replace('-', '', $codes[0])) . ' ') === 'backup' && $s->verifyCode(3, $codes[0]) === null);
check('nine backup codes are left', $s->backupCodesLeft(3) === 9);
check('a backup code belongs to one account only', $s->verifyCode(2, $codes[1]) === null);
$fresh = $s->regenerateBackupCodes(3);
check('new backup codes replace the old ones', count($fresh) === 10 && $s->verifyCode(3, $codes[1]) === null && $s->verifyCode(3, $fresh[0]) === 'backup');

$policy('optional'); check('enrolled users are prompted under optional', $s->requirement(3) === 'verify');
$policy('admins');   check('enrolled users are prompted under admins even when not administrators', $s->requirement(3) === 'verify');
$policy('all');      check('enrolled users are prompted under all', $s->requirement(3) === 'verify');
$policy('disabled'); check('disabled prompts nobody, enrolled or not', $s->requirement(3) === 'none');

// ---- throttling
$policy('all');
$results = [];
for ($i = 0; $i < 6; $i++) { $results[] = $s->attempt(3, '10.0.0.1', fn() => false)['status']; }
check('five wrong guesses then locked', $results === ['wrong', 'wrong', 'wrong', 'wrong', 'wrong', 'locked']);
$ran = false;
check('while locked even a right answer is not looked at', $s->attempt(3, '10.0.0.1', function () use (&$ran) { $ran = true; return true; })['status'] === 'locked' && !$ran);
check('another account is not locked by it', $s->attempt(2, '10.0.0.2', fn() => true)['status'] === 'ok');
for ($i = 0; $i < 10; $i++) { $s->attempt(3, "10.0.1.$i", fn() => false); }
check('the account is locked from a new address too', $s->attempt(3, '10.9.9.9', fn() => true)['status'] === 'locked');
$c->query("DELETE FROM auth_attempts");

// ---- exemption
$policy('all');
check('only a super admin can exempt', $s->setExempt(2, 3, true)['ok'] === false);
check('a super admin account can never be exempt', $s->setExempt(1, 1, true)['ok'] === false);
check('a super admin can exempt a user', $s->setExempt(1, 7, true)['ok'] && $s->requirement(7) === 'none' && $s->isExempt(7));
check('an exempt user who is enrolled is not prompted', $s->setExempt(1, 3, true)['ok'] && $s->requirement(3) === 'none');
$c->query("UPDATE users SET type = 1 WHERE id = 7");
check('an exemption does not survive promotion to super admin', $s->requirement(7) === 'enrol' && !$s->isExempt(7));
$c->query("UPDATE users SET type = 2 WHERE id = 7");
check('the exemption can be removed', $s->setExempt(1, 7, false)['ok'] && $s->requirement(7) === 'enrol' && $s->setExempt(1, 3, false)['ok'] && $s->requirement(3) === 'verify');
check('exemption changes are audited', (int)$c->query("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'Two-Factor Exemption%'")->fetch_row()[0] === 4);

// ---- admin reset
$enrol = function (int $id) use ($s, $code) { $sec = Totp::newSecret(); if (!$s->isEnrolled($id)) { $s->enrol($id, $sec, $code($sec)); } return $s->isEnrolled($id); };
foreach ([1, 2, 3, 4, 5, 7, 8] as $id) { $enrol($id); }
$mine = fn(int $id) => \App\Support\Permissions::parse((string)($c->query("SELECT r.permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = $id")->fetch_row()[0] ?? ''));
$reset = fn(int $actor, int $target) => $s->adminReset($actor, $mine($actor), $target)['ok'];
check('a clerk cannot reset anyone', !$reset(3, 7));
check('nobody resets their own account this way', !$reset(2, 2) && !$reset(1, 1));
check('a company administrator cannot reset a super admin', !$reset(2, 1) && $s->isEnrolled(1));
check('a company administrator cannot reset another company\'s user', !$reset(2, 8) && $s->isEnrolled(8));
check('a user manager cannot reset someone holding more than they do', !$reset(4, 2) && !$reset(4, 5) && $s->isEnrolled(5));
check('a user manager can reset someone holding no more', $reset(4, 3) && !$s->isEnrolled(3) && $s->backupCodesLeft(3) === 0);
check('a role-less user counts as the default staff access', !$reset(4, 7) && $reset(2, 7));
check('a company administrator can reset their own users', $reset(2, 5) && !$s->isEnrolled(5));
check('a super admin can reset anyone', $reset(1, 2) && $reset(1, 8) && !$s->isEnrolled(2) && !$s->isEnrolled(8));
check('resets are audited', (int)$c->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'Two-Factor Reset'")->fetch_row()[0] === 5);
check('a reset keeps an exemption', $s->setExempt(1, 7, true)['ok'] && $s->adminReset(1, [], 7)['ok'] && $s->isExempt(7));

// ---- deleting a user
$enrol(3);
$s->deleteUser(3);
check('deleting a user leaves no two-factor rows', (int)$c->query("SELECT (SELECT COUNT(*) FROM user_two_factor WHERE user_id = 3) + (SELECT COUNT(*) FROM user_two_factor_codes WHERE user_id = 3)")->fetch_row()[0] === 0);

// ---- the exemption can be withdrawn by what happens to the account
$c->query("DELETE FROM auth_attempts");
$s->setExempt(1, 7, true);
$s->revokeExemption(7, 2);
check('a withdrawn exemption is gone and audited', !$s->isExempt(7) && (int)$c->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'Two-Factor Exemption Removed' AND details LIKE '%changed%'")->fetch_row()[0] === 1);
$s->revokeExemption(7, 2);
check('withdrawing twice records nothing more', (int)$c->query("SELECT COUNT(*) FROM audit_logs WHERE details LIKE '%changed%'")->fetch_row()[0] === 1);

// ---- who holds more than whom
check('outranks: a role with more than the actor holds', $s->outranks(2, ['users_manage', 'invoices_view']) && !$s->outranks(3, ['users_manage', 'invoices_view']) && $s->outranks(7, ['users_manage']) && $s->outranks(1, \App\Support\Permissions::keys()));

// ---- the daily cap on wrong codes
$guess = function (bool $right = false, bool $counts = true) use ($s, $c) { $c->query("DELETE FROM auth_attempts"); return $s->attempt(4, '10.1.1.1', fn() => $right, $counts); };
$c->query("DELETE FROM notifications");
for ($i = 0; $i < 40; $i++) { $guess(false, false); }
check('failures that are not codes do not count towards the day', $guess(true)['status'] === 'ok');
$got = [];
for ($i = 0; $i < 29; $i++) { $got[] = $guess()['status']; }
check('29 wrong codes in a day are still allowed', array_unique($got) === ['wrong'] && (int)$c->query("SELECT COUNT(*) FROM notifications WHERE type = 'two_factor_lock'")->fetch_row()[0] === 0);
$guess(true);
check('a right code does not reset the day\'s count', $guess()['status'] === 'wrong');
$r = $guess(true);
check('after 30 even a right code is refused for the day', $r['status'] === 'locked' && !empty($r['daily']) && $r['wait'] > 0 && $r['wait'] <= 86400);
$guess(true);
check('reaching it is audited once', (int)$c->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'Two-Factor Daily Limit' AND tenant_id = 2")->fetch_row()[0] === 1);
$n = $c->query("SELECT user_id, tenant_id, message FROM notifications WHERE type = 'two_factor_lock'")->fetch_all(MYSQLI_ASSOC);
check('and the user is notified once', count($n) === 1 && (int)$n[0]['user_id'] === 4 && (int)$n[0]['tenant_id'] === 2 && str_contains($n[0]['message'], 'password'));
$c->query("UPDATE user_two_factor SET fail_day = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE user_id = 4");
check('the next day it starts again', $guess()['status'] === 'wrong' && (int)$c->query("SELECT fail_count FROM user_two_factor WHERE user_id = 4")->fetch_row()[0] === 1);
$c->query("UPDATE user_two_factor SET fail_day = CURDATE(), fail_count = 30 WHERE user_id = 4");
$s->disable(4);
check('a reset clears the day\'s count', $guess(true)['status'] === 'ok');

// ---- no APP_KEY: nobody new is enrolled, and nobody is locked out for it
$enrol(2); $s->disable(3);
$log = tempnam(sys_get_temp_dir(), 'nvlog'); ini_set('error_log', $log);
putenv('APP_KEY');
$sec = Totp::newSecret();
check('without APP_KEY nothing is enrolled', $s->enrol(3, $sec, $code($sec)) === null && !$s->isEnrolled(3));
$policy('all');
check('without APP_KEY nobody is made to enrol', $s->requirement(3) === 'none');
check('and that it was skipped is reported', $s->enforcementSkipped(3) && !$s->enforcementSkipped(2));
check('the mandatory choices cannot be saved without it', TwoFactorService::settingProblem(['sec_2fa_enforcement' => 'all']) !== null && str_contains((string)TwoFactorService::settingProblem(['sec_2fa_enforcement' => 'admins']), 'APP_KEY')
    && TwoFactorService::settingProblem(['sec_2fa_enforcement' => 'optional']) === null && TwoFactorService::settingProblem(['sec_2fa_enforcement' => 'disabled']) === null);
$secretOf2 = \App\Support\Crypto::decrypt((string)$c->query("SELECT secret FROM user_two_factor WHERE user_id = 2")->fetch_row()[0]);
$c->query("UPDATE user_two_factor SET last_step = 0");
check('a secret that cannot be decrypted is refused', $s->requirement(2) === 'verify' && $s->verifyCode(2, '123456') === null);
$text = (string)file_get_contents($log);
$enc = (string)$c->query("SELECT secret FROM user_two_factor WHERE user_id = 2")->fetch_row()[0];
check('and logged, naming the account but no secret', str_contains($text, 'decrypt') && str_contains($text, '#2') && str_contains($text, 'APP_KEY') && !str_contains($text, substr($enc, 7, 20)) && !str_contains($text, '123456'));
unlink($log);
putenv('APP_KEY=service-test-key');
check('with APP_KEY back the skip is over', !$s->enforcementSkipped(3) && $s->requirement(3) === 'enrol');
$policy('disabled');

// ---- a database that cannot answer must not let anyone in when a second step is wanted
$policy('all');
$c->query("DROP TABLE user_two_factor");
$threw = false;
try { $s->requirement(1); } catch (\RuntimeException $e) { $threw = true; }
check('with the table missing and the policy on, sign-in fails closed', $threw);
$policy('disabled');
check('with the policy disabled the table is not even read', $s->requirement(1) === 'none');
nv_done();
