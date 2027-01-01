<?php
/**
 * Two-factor sign-in end to end over HTTP: a copy of the app served by `php -S` on a fresh database, so the real
 * sign-in endpoints, gates, sessions, pages and the command-line recovery script run as deployed.
 */
require __DIR__ . '/_harness.php';
use App\Support\Totp;

if (!is_file("$root/classes/TwoFactor.php")) { check('two-factor endpoints exist', false); nv_done(); }
[$c, $db] = nv_fresh_db();
(new \App\Database\LegacySchemaCatchup($c))->run();

$tmp = sys_get_temp_dir() . '/nv2fa_' . bin2hex(random_bytes(4));
mkdir($tmp);
foreach (scandir($root) as $e) {
    if (in_array($e, ['.', '..', '.git', '.env', 'tests', 'logs', 'uploads', 'plugins', 'dist', 'build'], true)) continue;
    exec('cp -r ' . escapeshellarg("$root/$e") . ' ' . escapeshellarg("$tmp/$e"));
}
mkdir("$tmp/uploads");
mkdir("$tmp/sessions");
$port = random_int(20000, 45000);
$base = "http://127.0.0.1:$port/";
[$h, $u, $p] = nv_db_server();
file_put_contents("$tmp/.env", "DB_SERVER=$h\nDB_USERNAME=$u\nDB_PASSWORD=$p\nDB_NAME=$db\nAPP_URL=$base\nAUTO_MIGRATE=0\nAPP_KEY=test-key-for-two-factor\n");
file_put_contents("$tmp/install/installed.lock", 'test');
$server = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sessions", '-S', "127.0.0.1:$port", '-t', $tmp],
    [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(function () use ($server, $tmp) { proc_terminate($server); exec('rm -rf ' . escapeshellarg($tmp)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

/** A browser with its own cookie. */
final class Browser
{
    public string $cookie = '';
    public string $token = '';

    public function req(string $path, ?array $post = null): array
    {
        global $base;
        $headers = [];
        if ($this->cookie !== '') $headers[] = "Cookie: {$this->cookie}";
        if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $body = file_get_contents($base . $path, false, stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST', 'header' => $headers, 'content' => $post === null ? '' : http_build_query($post),
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]));
        foreach ($http_response_header as $line) {
            if (preg_match('/^Set-Cookie: (NUVISERPXSESSID=[^;]+)/i', $line, $m)) $this->cookie = $m[1];
        }
        preg_match('~ (\d{3})~', $http_response_header[0], $m);
        return [(int)$m[1], (string)$body];
    }
    /** Fetch a sign-in page once, for its security token. */
    public function open(string $page = 'admin/login.php'): self
    {
        $html = $this->req($page)[1];
        if (preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m)) $this->token = $m[1];
        return $this;
    }
    /** POST with the token; the decoded reply. */
    public function post(string $url, array $data = []): array
    {
        $r = $this->req($url, $data + ['csrf_token' => $this->token]);
        return (json_decode($r[1], true) ?: ['status' => 'not json: ' . substr($r[1], 0, 300)]) + ['http' => $r[0]];
    }
    public function login(string $user, string $pass = 'Right#Pass1'): array
    {
        if ($this->token === '') $this->open();
        return $this->post('classes/Login.php?f=login', ['username' => $user, 'password' => $pass]);
    }
    public function signedIn(): bool { return (json_decode($this->req('admin/session_ping.php')[1], true)['ok'] ?? null) === true; }
    public function portalSignedIn(): bool { return $this->req('portal/employee.php')[0] === 200 && str_contains($this->req('portal/employee.php')[1], 'Payslips'); }
}
$one = fn(string $sql) => $c->query($sql)->fetch_row()[0] ?? null;
$policy = function (string $v) use ($c) {
    $c->query("DELETE FROM system_info WHERE meta_field = 'sec_2fa_enforcement'");
    $c->query("INSERT INTO system_info (meta_field, meta_value) VALUES ('sec_2fa_enforcement', '$v')");
};
$fresh = function () use ($c) { $c->query("UPDATE user_two_factor SET last_step = 0"); $c->query("DELETE FROM auth_attempts"); };
$secrets = [];
$code = function (string $user) use (&$secrets) { return Totp::code(Totp::base32Decode($secrets[$user]), intdiv(time(), 30)); };
$wrong = function (string $user) use (&$secrets) {
    $k = Totp::base32Decode($secrets[$user]); $t = intdiv(time(), 30);
    $right = array_map(fn($d) => Totp::code($k, $t + $d), [-2, -1, 0, 1, 2]);
    foreach (['111111', '222222', '333333', '444444', '555555', '666666'] as $x) if (!in_array($x, $right, true)) return $x;
};

// ---- data ---------------------------------------------------------------------------------------------------------
$pw = password_hash('Right#Pass1', PASSWORD_BCRYPT);
$c->query("INSERT INTO tenants (id,tenant_code,name,status) VALUES (2,'T2','Kava Traders Ltd',1),(3,'T3','Other Ltd',1)");
$c->query("DELETE FROM users");
$all = implode(',', \App\Support\Permissions::keys());
$c->query("INSERT INTO roles (id,tenant_id,name,permissions,status) VALUES (10,2,'Company Administrator','$all',1),(11,2,'Clerk','invoices_view',1),(12,2,'User manager','users_manage,invoices_view',1)");
foreach ([[1,1,'boss',1,'null','null'], [2,2,'cadmin',2,10,'null'], [3,2,'clerk',2,11,1], [4,2,'umgr',2,12,'null'], [5,2,'demo',2,11,'null'], [6,3,'foreign',2,'null','null']] as [$id, $t, $name, $type, $role, $emp]) {
    $c->query("INSERT INTO users (id,tenant_id,firstname,lastname,username,email,password,type,role_id,employee_id,status) VALUES ($id,$t,'F','$name','$name','$name@kava.fj','$pw',$type,$role,$emp,1)");
}
$c->query("INSERT INTO employee_list (id,tenant_id,employee_code,firstname,lastname,email,status,delete_flag) VALUES (1,2,'E1','Cal','Clerk','clerk@kava.fj',1,0),(2,2,'E2','Ana','Lee','ana@kava.fj',1,0)");
$c->query("INSERT INTO employee_portal_users (tenant_id,employee_id,email,password,status) VALUES (2,2,'ana@kava.fj','$pw',1)");
$c->query("INSERT INTO party_list (id,tenant_id,type,name,party_code,email,delete_flag) VALUES (1,2,'customer','Buyer','C1','buyer@x.fj',0)");
$c->query("INSERT INTO customer_portal_users (id,tenant_id,party_id,email,password,status) VALUES (1,2,1,'buyer@x.fj','$pw',1)");
$key = \App\Support\ApiKey::generate();
$c->query("INSERT INTO api_keys (tenant_id,name,api_key,key_hash,key_prefix,permissions,status) VALUES (2,'k','{$key['display']}','{$key['hash']}','{$key['prefix']}','read_parties',1)");
$give = function (string $name) use ($c, &$secrets) {
    $id = (int)$c->query("SELECT id FROM users WHERE username = '$name'")->fetch_row()[0];
    $secrets[$name] = Totp::newSecret();
    putenv('APP_KEY=test-key-for-two-factor');
    $enc = \App\Support\Crypto::encrypt($secrets[$name]);
    $c->query("INSERT INTO user_two_factor (user_id, secret, enabled_at) VALUES ($id, '$enc', NOW()) ON DUPLICATE KEY UPDATE secret = '$enc', enabled_at = NOW(), last_step = 0");
};

// ---- the policy setting -------------------------------------------------------------------------------------------
$boss = new Browser();
check('with no setting everybody signs in as before', $boss->login('boss')['status'] === 'success' && $boss->signedIn());
$cadmin = new Browser(); $cadmin->login('cadmin');
$clerk = new Browser(); $clerk->login('clerk');
$save = fn(Browser $b, $v) => $b->req('classes/SystemSettings.php?f=update_settings', ['sec_2fa_enforcement' => $v, 'csrf_token' => $b->token]);
foreach (['optional', 'admins', 'all', 'disabled', 'optional'] as $v) {
    $save($boss, $v);
    check("the developer can save the policy '$v'", $one("SELECT meta_value FROM system_info WHERE meta_field='sec_2fa_enforcement'") === $v
        && (int)$one("SELECT COUNT(*) FROM system_info WHERE meta_field='sec_2fa_enforcement'") === 1);
}
check('the security page shows the saved choice', (bool)preg_match('/value="optional"\s+selected/', $boss->req('admin/?page=settings/security')[1]));
foreach (['everyone', '', ['all'], "all' OR '1"] as $bad) {
    $r = $save($boss, $bad);
    check('a value not on the list is refused: ' . json_encode($bad), str_contains($r[1], '"failed"') && $one("SELECT meta_value FROM system_info WHERE meta_field='sec_2fa_enforcement'") === 'optional');
}
$r = $boss->req('classes/SystemSettings.php?f=update_settings', ['SEC_2FA_ENFORCEMENT' => 'all', 'csrf_token' => $boss->token]);
check('the setting cannot be slipped in under another spelling', str_contains($r[1], '"failed"') && (int)$one("SELECT COUNT(*) FROM system_info WHERE meta_field='sec_2fa_enforcement'") === 1);
check('a company administrator cannot save it', $save($cadmin, 'disabled')[0] === 403);
check('a clerk cannot save it', $save($clerk, 'disabled')[0] === 403 && $one("SELECT meta_value FROM system_info WHERE meta_field='sec_2fa_enforcement'") === 'optional');

// ---- the second step at sign-in -----------------------------------------------------------------------------------
$policy('optional');
$give('clerk');
$c->query("UPDATE users SET last_login = NULL");
$audits = fn(string $like) => (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action = '$like'");
$before = $audits('User Login');
$b = new Browser();
$r = $b->login('clerk');
check('an enrolled user is asked for a code', $r['status'] === 'two_factor' && $r['mode'] === 'verify');
check('the password alone opens nothing', !$b->signedIn() && str_contains($b->req('admin/?page=home')[1], 'login.php'));
check('no staff action runs in between', $b->post('classes/Master.php?f=optimize_db')['http'] === 401 && $b->post('classes/SystemSettings.php?f=switch_tenant', ['tenant_id' => 3])['http'] === 401
    && $b->post('classes/TwoFactor.php?f=disable', ['password' => 'Right#Pass1', 'code' => $code('clerk')])['http'] === 401);
check('no sign-in is recorded yet', $one("SELECT last_login FROM users WHERE id=3") === null && $audits('User Login') === $before);
$sessionFile = fn(Browser $br) => "$tmp/sessions/sess_" . explode('=', $br->cookie)[1];
$data = (string)file_get_contents($sessionFile($b));
check('only a pending marker is kept in the session', str_contains($data, '2fa_pending') && !str_contains($data, 'userdata'));
foreach (['two_factor', 'two_factor_setup', 'two_factor_enrol', 'two_factor_cancel', 'portal_two_factor'] as $f) {
    check("GET is refused: $f", $b->req("classes/Login.php?f=$f")[0] === 405);
    check("POST without the token is refused: $f", (json_decode($b->req("classes/Login.php?f=$f", ['code' => $code('clerk')])[1], true)['status'] ?? '') === 'failed');
}
check('the refused posts did not use the code or sign anyone in', (int)$one("SELECT last_step FROM user_two_factor WHERE user_id=3") === 0 && !$b->signedIn());
check('an enrolled user cannot start a new set-up with the password alone', $b->post('classes/Login.php?f=two_factor_setup')['status'] !== 'success'
    && $b->post('classes/Login.php?f=two_factor_enrol', ['code' => '123456'])['status'] !== 'success');
check('a wrong code is refused and audited', $b->post('classes/Login.php?f=two_factor', ['code' => $wrong('clerk')])['status'] === 'incorrect' && !$b->signedIn()
    && $audits('Two-Factor Failed Code') === 1 && (int)$one("SELECT tenant_id FROM audit_logs WHERE action='Two-Factor Failed Code'") === 2);
$oldCookie = $b->cookie;
$used = $code('clerk');
check('the right code signs in', $b->post('classes/Login.php?f=two_factor', ['code' => $used])['status'] === 'success' && $b->signedIn());
check('the session id changes at each step', $b->cookie !== $oldCookie);
check('the sign-in is recorded only now', $one("SELECT last_login FROM users WHERE id=3") !== null && $audits('User Login') === $before + 1);
check('the signed-in session carries no password or pending marker', !str_contains($s = (string)file_get_contents($sessionFile($b)), '2fa_pending') && !str_contains($s, '$2y$'));
$b2 = new Browser(); $b2->login('clerk');
check('the same code cannot be used again', $b2->post('classes/Login.php?f=two_factor', ['code' => $used])['status'] === 'incorrect' && !$b2->signedIn());

// throttling
$fresh();
$t = new Browser(); $t->login('clerk');
$got = [];
for ($i = 0; $i < 6; $i++) { $got[] = $t->post('classes/Login.php?f=two_factor', ['code' => $wrong('clerk')])['status']; }
check('five wrong codes lock the account', $got === ['incorrect', 'incorrect', 'incorrect', 'incorrect', 'incorrect', 'locked']);
$t2 = new Browser(); $t2->login('clerk');
check('a new sign-in does not get a new set of guesses', $t2->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')])['status'] === 'locked' && !$t2->signedIn());
$fresh();

// the marker runs out, or stops matching the account
$e = new Browser(); $e->login('clerk');
file_put_contents($sessionFile($e), preg_replace('/s:7:"expires";i:\d+;/', 's:7:"expires";i:1000;', (string)file_get_contents($sessionFile($e))));
check('the second step expires', $e->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')])['status'] === 'expired' && !$e->signedIn());
$data = new Browser(); $data->login('clerk');
preg_match('/s:7:"expires";i:(\d+);/', (string)file_get_contents($sessionFile($data)), $m);
check('and it is open for five minutes', abs((int)($m[1] ?? 0) - time() - 300) <= 5);
foreach ([
    'the password changes' => ["UPDATE users SET password='" . password_hash('Other#Pass2', PASSWORD_BCRYPT) . "' WHERE id=3", "UPDATE users SET password='$pw' WHERE id=3"],
    'the account is switched off' => ["UPDATE users SET status=0 WHERE id=3", "UPDATE users SET status=1 WHERE id=3"],
    'the company is closed' => ["UPDATE tenants SET status=0 WHERE id=2", "UPDATE tenants SET status=1 WHERE id=2"],
] as $what => [$do, $undo]) {
    $fresh();
    $x = new Browser(); $x->login('clerk');
    $c->query($do);
    $r = $x->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')]);
    check("refused at step 2 when $what meanwhile", $r['status'] !== 'success' && !$x->signedIn());
    $c->query($undo);
}
$fresh();
$x = new Browser(); $x->login('clerk'); $x->post('classes/Login.php?f=two_factor_cancel');
check('cancel drops the pending sign-in', $x->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')])['status'] === 'expired' && !$x->signedIn());
$x = new Browser();
check('a code without a password step is nothing', $x->open()->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')])['status'] === 'expired' && !$x->signedIn());
$x = new Browser(); $x->login('boss'); $x->login('clerk');
check('signing in as someone else drops the first session while the code is awaited', !$x->signedIn());
check('a wrong password still says nothing about two-factor', (new Browser())->login('clerk', 'nope')['status'] === 'incorrect');

// ---- password reset never removes it -------------------------------------------------------------------------------
$fresh();
$c->query("UPDATE users SET username='clerk@kava.fj' WHERE id=3");
$c->query("INSERT INTO otp_tokens (user_id,email,otp_code,expires_at,status) VALUES (3,'clerk@kava.fj','" . hash('sha256', '123456') . "', DATE_ADD(NOW(), INTERVAL 1 DAY), 0)");
$x = (new Browser())->open();
check('the password can be reset', $x->post('classes/Login.php?f=reset_password_otp', ['email' => 'clerk@kava.fj', 'otp_code' => '123456', 'password' => 'Brand#New123'])['status'] === 'success' && !$x->signedIn());
check('and the code is still asked for afterwards', $x->login('clerk@kava.fj', 'Brand#New123')['status'] === 'two_factor' && !$x->signedIn());
$c->query("UPDATE users SET username='clerk', password='$pw' WHERE id=3");

// ---- forced enrolment ----------------------------------------------------------------------------------------------
$fresh();
$live = new Browser(); $live->login('cadmin');
check('optional: an un-enrolled administrator just signs in', $live->signedIn());
$policy('admins');
check('a session already open stays open when the policy becomes mandatory', $live->signedIn());
$a = new Browser(); $r = $a->login('cadmin');
check('at the next sign-in the company administrator must set it up', $r['status'] === 'two_factor' && $r['mode'] === 'enrol' && !$a->signedIn());
check('no code can stand in for setting it up', $a->post('classes/Login.php?f=two_factor', ['code' => '123456'])['status'] !== 'success' && !$a->signedIn());
$s = $a->post('classes/Login.php?f=two_factor_setup');
check('the set-up gives a QR picture made here and the key as text', $s['status'] === 'success' && str_starts_with($s['qr'], 'data:image/svg+xml;base64,') && preg_match('/^([A-Z2-7]{4} ){7}[A-Z2-7]{4}$/', $s['key']));
check('asking again shows the same key', $a->post('classes/Login.php?f=two_factor_setup')['key'] === $s['key']);
$other = new Browser(); $other->login('cadmin');
check('another browser gets its own key', $other->post('classes/Login.php?f=two_factor_setup')['key'] !== $s['key']);
$secrets['cadmin'] = str_replace(' ', '', $s['key']);
check('a wrong first code does not enrol', $a->post('classes/Login.php?f=two_factor_enrol', ['code' => $wrong('cadmin')])['status'] === 'incorrect' && !$a->signedIn()
    && $one("SELECT secret FROM user_two_factor WHERE user_id=2") === null);
$r = $a->post('classes/Login.php?f=two_factor_enrol', ['code' => $code('cadmin')]);
check('the right first code enrols, signs in and hands over ten backup codes', $r['status'] === 'success' && count($r['backup_codes']) === 10 && $a->signedIn());
$backup = $r['backup_codes'];
check('enrolment is audited', $audits('Two-Factor Enabled') === 1);
check('the other half-done set-up cannot replace it', $other->post('classes/Login.php?f=two_factor_enrol', ['code' => '123456'])['status'] !== 'success' && !$other->signedIn());
$a = new Browser(); $a->login('cadmin');
check('a backup code signs in', $a->post('classes/Login.php?f=two_factor', ['code' => $backup[0]])['status'] === 'success' && $a->signedIn());
$a = new Browser(); $a->login('cadmin');
check('but only once', $a->post('classes/Login.php?f=two_factor', ['code' => $backup[0]])['status'] === 'incorrect' && !$a->signedIn());
$k = new Browser();
check('admins: a clerk without it just signs in', (function () use ($c, $k) { $c->query("UPDATE user_two_factor SET secret=NULL WHERE user_id=3"); return $k->login('clerk')['status'] === 'success'; })());
$c->query("DELETE FROM auth_attempts");
check('admins: the super admin must set it up', (new Browser())->login('boss')['mode'] === 'enrol');

// ---- self service --------------------------------------------------------------------------------------------------
$fresh(); $policy('optional');
$me = new Browser(); $me->login('clerk');
$page = $me->req('admin/?page=user/two_factor')[1];
check('the account page offers set-up', str_contains($page, 'Two-factor sign-in') && str_contains($page, 'tfa-start-frm'));
check('My Account links to it', str_contains($me->req('admin/?page=user')[1], 'page=user/two_factor'));
foreach (['start', 'confirm', 'disable', 'regenerate', 'reset', 'exempt'] as $f) {
    check("GET is refused: TwoFactor $f", $me->req("classes/TwoFactor.php?f=$f")[0] === 405);
    check("no token is refused: TwoFactor $f", $me->req("classes/TwoFactor.php?f=$f", ['id' => 2])[0] === 419);
    check("signed out is refused: TwoFactor $f", (new Browser())->req("classes/TwoFactor.php?f=$f", ['id' => 2])[0] === 401);
}
check('setting up needs the password', $me->post('classes/TwoFactor.php?f=start', ['password' => 'nope'])['status'] === 'failed');
$s = $me->post('classes/TwoFactor.php?f=start', ['password' => 'Right#Pass1']);
$secrets['clerk'] = str_replace(' ', '', $s['key'] ?? '');
check('set-up gives a key', $s['status'] === 'success' && strlen($secrets['clerk']) === 32);
check('a wrong code does not turn it on', $me->post('classes/TwoFactor.php?f=confirm', ['code' => $wrong('clerk')])['status'] === 'failed');
$r = $me->post('classes/TwoFactor.php?f=confirm', ['code' => $code('clerk')]);
check('the right code turns it on with ten backup codes', $r['status'] === 'success' && count($r['backup_codes']) === 10);
$mine = $r['backup_codes'];
check('the codes are not shown again', !str_contains($me->req('admin/?page=user/two_factor')[1], $mine[0]));
$fresh();
check('new codes need the password', $me->post('classes/TwoFactor.php?f=regenerate', ['password' => 'nope', 'code' => $code('clerk')])['status'] === 'failed');
check('and a code', $me->post('classes/TwoFactor.php?f=regenerate', ['password' => 'Right#Pass1', 'code' => $wrong('clerk')])['status'] === 'failed');
$r = $me->post('classes/TwoFactor.php?f=regenerate', ['password' => 'Right#Pass1', 'code' => $code('clerk')]);
check('with both, a new set replaces the old', $r['status'] === 'success' && count($r['backup_codes']) === 10 && !array_intersect($r['backup_codes'], $mine));
$mine = $r['backup_codes'];
$fresh(); $policy('all');
check('it cannot be turned off when it is mandatory', $me->post('classes/TwoFactor.php?f=disable', ['password' => 'Right#Pass1', 'code' => $code('clerk')])['status'] === 'failed'
    && $one("SELECT secret FROM user_two_factor WHERE user_id=3") !== null);
$policy('optional');
check('turning off needs the password', $me->post('classes/TwoFactor.php?f=disable', ['password' => 'nope', 'code' => $code('clerk')])['status'] === 'failed');
check('turning off needs a code', $me->post('classes/TwoFactor.php?f=disable', ['password' => 'Right#Pass1', 'code' => ''])['status'] === 'failed');
check('with both it is turned off', $me->post('classes/TwoFactor.php?f=disable', ['password' => 'Right#Pass1', 'code' => $mine[0]])['status'] === 'success'
    && $one("SELECT secret FROM user_two_factor WHERE user_id=3") === null && (new Browser())->login('clerk')['status'] === 'success');
$policy('disabled');
check('nothing can be set up while it is disabled', $me->post('classes/TwoFactor.php?f=start', ['password' => 'Right#Pass1'])['status'] === 'failed');
check('disabled: even an enrolled account signs in with the password', (new Browser())->login('cadmin')['status'] === 'success');

// ---- Users.php cannot write two-factor fields -----------------------------------------------------------------------
$policy('optional');
$boss = new Browser(); $boss->login('boss');
$boss->req('classes/Users.php?f=save', ['csrf_token' => $boss->token, 'id' => 2, 'firstname' => 'F', 'lastname' => 'cadmin', 'username' => 'cadmin', 'email' => 'cadmin@kava.fj', 'type' => 2, 'role_id' => 10, 'status' => 1,
    'secret' => '', 'exempt' => 1, 'enabled_at' => '', 'last_step' => 0, 'two_factor_secret' => '']);
check('saving a user cannot touch their two-factor fields', (int)$one("SELECT exempt FROM user_two_factor WHERE user_id=2") === 0 && $one("SELECT secret FROM user_two_factor WHERE user_id=2") !== null);

// ---- administrator reset and exemption ------------------------------------------------------------------------------
$fresh();
$give('clerk'); $give('umgr'); $give('foreign'); $give('boss');
$signInWith = function (string $name) use ($code, $fresh) { $fresh(); $br = new Browser(); $br->login($name); $br->post('classes/Login.php?f=two_factor', ['code' => $code($name)]); return $br; };
$ca = $signInWith('cadmin'); $um = $signInWith('umgr'); $boss = $signInWith('boss');
$list = $ca->req('admin/?page=user/list')[1];
check('the user list offers a reset to a company administrator', str_contains($list, 'class="dropdown-item reset_2fa"') && !str_contains($list, 'Exempt from two-factor'));
$reset = fn(Browser $br, int $id) => $br->post('classes/TwoFactor.php?f=reset', ['id' => $id]);
check('a company administrator cannot reset the super admin or another company', $reset($ca, 1)['status'] === 'failed' && $reset($ca, 6)['status'] === 'failed'
    && $one("SELECT COUNT(*) FROM user_two_factor WHERE user_id IN (1,6) AND secret IS NOT NULL") == 2);
check('nobody with less access can reset someone with more', $reset($um, 2)['status'] === 'failed' && $one("SELECT secret FROM user_two_factor WHERE user_id=2") !== null);
check('a company administrator can reset their own staff', $reset($ca, 3)['status'] === 'success' && $one("SELECT secret FROM user_two_factor WHERE user_id=3") === null);
check('a super admin can reset anyone', $reset($boss, 6)['status'] === 'success' && $one("SELECT secret FROM user_two_factor WHERE user_id=6") === null);
check('a company administrator cannot exempt anyone', $ca->post('classes/TwoFactor.php?f=exempt', ['id' => 5, 'exempt' => 1])['status'] === 'failed');
check('a super admin cannot be exempted', $boss->post('classes/TwoFactor.php?f=exempt', ['id' => 1, 'exempt' => 1])['status'] === 'failed');
check('a super admin exempts the demo login', $boss->post('classes/TwoFactor.php?f=exempt', ['id' => 5, 'exempt' => 1])['status'] === 'success');
$policy('all');
$d = new Browser();
check('the exempt login signs in with its password under "all"', $d->login('demo')['status'] === 'success' && $d->signedIn());
$list = $boss->req('admin/?page=user/list')[1];
check('the exemption is labelled on the user list', str_contains($boss->req('classes/SystemSettings.php?f=switch_tenant', ['tenant_id' => 2, 'csrf_token' => $boss->token])[1], 'success')
    && str_contains($boss->req('admin/?page=user/list')[1], '2FA exempt') && str_contains($boss->req('admin/?page=user/list')[1], 'Remove 2FA exemption'));
check('and on the user form', str_contains($boss->req('admin/?page=user/manage_user&id=5')[1], 'Exempt from two-factor sign-in'));
check('a super admin removes it again', $boss->post('classes/TwoFactor.php?f=exempt', ['id' => 5, 'exempt' => 0])['status'] === 'success' && (new Browser())->login('demo')['mode'] === 'enrol');

// ---- employee portal -------------------------------------------------------------------------------------------------
$fresh(); $policy('optional');
$portalLogin = function (string $who) { $br = (new Browser())->open('portal/employee_login.php'); return [$br, $br->post('classes/Master.php?f=employee_portal_login', ['email' => $who, 'password' => 'Right#Pass1'])]; };
[$br, $r] = $portalLogin('clerk');
check('staff without it sign in to the portal as before', $r['status'] === 'success' && $br->portalSignedIn());
$give('clerk');
[$br, $r] = $portalLogin('clerk');
check('staff with it are asked for a code at the portal', $r['status'] === 'two_factor' && !$br->portalSignedIn() && !$br->signedIn());
check('a wrong code is refused', $br->post('classes/Login.php?f=portal_two_factor', ['code' => $wrong('clerk')])['status'] === 'incorrect' && !$br->portalSignedIn());
check('a portal step does not open the main app', $br->post('classes/Login.php?f=two_factor', ['code' => $code('clerk')])['status'] === 'expired' && !$br->signedIn());
check('the right code opens the portal only', $br->post('classes/Login.php?f=portal_two_factor', ['code' => $code('clerk')])['status'] === 'success' && $br->portalSignedIn() && !$br->signedIn());
$fresh();
[$br, $r] = $portalLogin('clerk');
$c->query("UPDATE employee_list SET status=0 WHERE id=1");
check('an employee who left meanwhile is refused at step 2', $br->post('classes/Login.php?f=portal_two_factor', ['code' => $code('clerk')])['status'] !== 'success' && !$br->portalSignedIn());
$c->query("UPDATE employee_list SET status=1 WHERE id=1");
$fresh(); $c->query("UPDATE user_two_factor SET secret=NULL WHERE user_id=3"); $policy('all');
[$br, $r] = $portalLogin('clerk');
check('staff who must set it up are sent to the main app first', $r['status'] === 'failed' && str_contains($r['msg'], 'main app') && !$br->portalSignedIn()
    && $br->post('classes/Login.php?f=portal_two_factor', ['code' => '123456'])['status'] !== 'success');
[$br, $r] = $portalLogin('ana@kava.fj');
check('portal-only employees are unchanged', $r['status'] === 'success' && $br->portalSignedIn());
$cu = (new Browser())->open('portal/login.php');
check('the customer portal is unchanged', $cu->post('classes/Master.php?f=customer_login', ['email' => 'buyer@x.fj', 'password' => 'Right#Pass1'])['status'] === 'success');
$ch = stream_context_create(['http' => ['header' => "Authorization: Bearer {$key['key']}", 'ignore_errors' => true]]);
$api = file_get_contents($base . 'api/v1/parties.php?list=1', false, $ch);
check('API keys are unchanged', str_contains($http_response_header[0], ' 200') && str_contains($api, 'Buyer'));

// ---- a set-password link gives no session ----------------------------------------------------------------------------
$tk = bin2hex(random_bytes(32));
$c->query("INSERT INTO users (id,tenant_id,firstname,lastname,username,email,password,type,role_id,status,email_verify_token,email_verify_expires) VALUES (7,2,'N','New','new@kava.fj','new@kava.fj','" . \App\Services\StaffAccessService::UNSET . "',2,11,1,'" . hash('sha256', $tk) . "', DATE_ADD(NOW(), INTERVAL 1 DAY))");
$n = (new Browser())->open("set_password.php?token=$tk");
check('a set-password link signs nobody in', $n->post('classes/Master.php?f=staff_set_password', ['token' => $tk, 'password' => 'Brand#New123', 'confirm' => 'Brand#New123'])['status'] === 'success' && !$n->signedIn() && !$n->portalSignedIn());
check('and the first sign-in still has to set it up', $n->login('new@kava.fj', 'Brand#New123')['mode'] === 'enrol' && !$n->signedIn());

// ---- deleting a user, and command-line recovery ------------------------------------------------------------------------
$fresh(); $policy('optional'); $give('clerk');
$boss = $signInWith('boss');
$cli = function (string $args) use ($tmp) { exec('cd ' . escapeshellarg($tmp) . ' && ' . escapeshellarg(PHP_BINARY) . " bin/reset-2fa.php $args 2>&1", $out, $rc); return [$rc, implode("\n", $out)]; };
$r = $boss->req('bin/reset-2fa.php');
check('the recovery script refuses to run over the web', $r[0] === 404 && trim($r[1]) === '' && $one("SELECT secret FROM user_two_factor WHERE user_id=3") !== null);
check('it needs a username', $cli('')[0] !== 0);
check('it says when there is no such user', $cli('nobody')[0] !== 0);
[$rc, $out] = $cli('clerk');
check('it resets the named user', $rc === 0 && $one("SELECT secret FROM user_two_factor WHERE user_id=3") === null && (new Browser())->login('clerk')['status'] === 'success');
check('and audits it under their company', (int)$one("SELECT COUNT(*) FROM audit_logs WHERE action='Two-Factor Reset' AND tenant_id=2 AND details LIKE '%command line%'") === 1);
$give('clerk');
$r = $boss->post('classes/Users.php?f=delete', ['id' => 3]);
check('deleting a user removes their two-factor rows', $r['status'] === 'success' && (int)$one("SELECT (SELECT COUNT(*) FROM user_two_factor WHERE user_id=3) + (SELECT COUNT(*) FROM user_two_factor_codes WHERE user_id=3)") === 0);

$log = is_file("$tmp/logs/php_errors.log") ? (string)file_get_contents("$tmp/logs/php_errors.log") : '';
$log .= (string)file_get_contents("$tmp/server.log");
$bad = preg_grep('/(PHP )?(Fatal error|Warning|Notice|Deprecated).*(TwoFactor|Totp|Login\.php|phpqrcode|two_factor|reset-2fa|user\/list|manage_user|EmployeePortal)/i', explode("\n", $log));
check('no PHP errors or warnings from these paths' . ($bad ? ': ' . implode(' | ', array_slice($bad, 0, 3)) : ''), !$bad);
nv_done();
