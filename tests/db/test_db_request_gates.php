<?php
/**
 * End to end over HTTP: links cannot change anything (POST + token), a closed company is refused everywhere,
 * and the portal heads invoices with the company's own letterhead. A copy of the app is served by `php -S`
 * against a fresh database, so the real gates run exactly as deployed.
 */
require __DIR__ . '/_harness.php';

[$c, $db] = nv_fresh_db();
(new \App\Database\LegacySchemaCatchup($c))->run();

// ---- a throw-away copy of the app -------------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/nvgate_' . bin2hex(random_bytes(4));
mkdir($tmp);
foreach (scandir($root) as $e) {
    if (in_array($e, ['.', '..', '.git', '.env', 'tests', 'logs', 'uploads', 'plugins', 'dist', 'libs', 'build'], true)) continue;
    exec('cp -r ' . escapeshellarg("$root/$e") . ' ' . escapeshellarg("$tmp/$e"));
}
mkdir("$tmp/uploads");
mkdir("$tmp/sessions");
$port = random_int(20000, 45000);
$base = "http://127.0.0.1:$port/";
[$h, $u, $p] = nv_db_server();
file_put_contents("$tmp/.env", "DB_SERVER=$h\nDB_USERNAME=$u\nDB_PASSWORD=$p\nDB_NAME=$db\nAPP_URL=$base\nAUTO_MIGRATE=0\n");
file_put_contents("$tmp/install/installed.lock", 'test');
$server = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sessions", '-S', "127.0.0.1:$port", '-t', $tmp],
    [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(function () use ($server, $tmp) { proc_terminate($server); exec('rm -rf ' . escapeshellarg($tmp)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

/** A browser with its own cookie. @return array{0:int,1:string} status and body */
function visitor(): callable
{
    global $base;
    $cookie = '';
    return function (string $path, ?array $post = null, array $headers = []) use (&$cookie, $base): array {
        if ($cookie !== '') $headers[] = "Cookie: $cookie";
        if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $body = file_get_contents($base . $path, false, stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST', 'header' => $headers, 'content' => $post === null ? '' : http_build_query($post),
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]));
        foreach ($http_response_header as $line) {
            if (preg_match('/^Set-Cookie: (NUVISERPXSESSID=[^;]+)/i', $line, $m)) $cookie = $m[1];
        }
        preg_match('~ (\d{3})~', $http_response_header[0], $m);
        return [(int)$m[1], (string)$body];
    };
}
function token_in(string $html): string
{
    return preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m) || preg_match('/name="csrf-token" content="([a-f0-9]{64})"/', $html, $m) ? $m[1] : '';
}
function status_of(array $r): string { return (string)(json_decode($r[1], true)['status'] ?? ''); }

// ---- data: company 2 is the one that gets closed ----------------------------------------------------------------
$pw = password_hash('Right#Pass1', PASSWORD_BCRYPT);
$c->query("INSERT INTO tenants (id,tenant_code,name,email,phone,address,status) VALUES (2,'T2','Kava Traders Ltd','hello@kava.fj','555 1234','1 Reef Road\nLautoka',1)");
$c->query("UPDATE tenants SET tin='99-12345' WHERE id=2");
$c->query("INSERT INTO system_info (meta_field, meta_value) VALUES ('address','PLATFORM STREET 1')");
$c->query("DELETE FROM users");
$c->query("INSERT INTO users (id,tenant_id,firstname,lastname,username,password,type,status) VALUES
 (1,1,'Su','Per','boss','$pw',1,1),(2,2,'Ta','Ff','staff','$pw',2,1)");
$c->query("INSERT INTO employee_list (id,tenant_id,employee_code,firstname,lastname,email,status,delete_flag) VALUES (1,2,'E1','Ana','Lee','ana@kava.fj',1,0)");
$c->query("INSERT INTO employee_portal_users (tenant_id,employee_id,email,password,status) VALUES (2,1,'ana@kava.fj','$pw',1)");
$c->query("INSERT INTO party_list (id,tenant_id,type,name,party_code,email,delete_flag) VALUES (1,2,'customer','Buyer','C1','buyer@x.fj',0)");
$c->query("INSERT INTO customer_portal_users (id,tenant_id,party_id,email,password,status) VALUES (1,2,1,'buyer@x.fj','$pw',1)");
$c->query("INSERT INTO invoice_list (id,tenant_id,invoice_no,party_id,invoice_date,total,balance,status) VALUES (1,2,'INV-1',1,CURDATE(),10,10,'unpaid')");
$key = \App\Support\ApiKey::generate();
$c->query("INSERT INTO api_keys (tenant_id,name,api_key,key_hash,key_prefix,permissions,status) VALUES (2,'k','{$key['display']}','{$key['hash']}','{$key['prefix']}','read_parties',1)");
check('seed data is in place', $c->query("SELECT (SELECT COUNT(*) FROM users)+(SELECT COUNT(*) FROM invoice_list)+(SELECT COUNT(*) FROM api_keys)+(SELECT COUNT(*) FROM customer_portal_users)")->fetch_row()[0] == 5);

// ---- sign-in needs POST + token ---------------------------------------------------------------------------------
$signIn = function (callable $b, string $user): array {
    $t = token_in($b('admin/login.php')[1]);
    return $b('classes/Login.php?f=login', ['username' => $user, 'password' => 'Right#Pass1', 'csrf_token' => $t]);
};
$boss = visitor();
check('login without the token is refused', status_of($boss('classes/Login.php?f=login', ['username' => 'boss', 'password' => 'Right#Pass1'])) === 'failed');
check('login by GET is refused', $boss('classes/Login.php?f=login')[0] === 405);
check('the sign-in form carries a token that works', status_of($signIn($boss, 'boss')) === 'success');
$staff = visitor();
check('company staff sign in while the company is active', status_of($signIn($staff, 'staff')) === 'success');

// ---- a link cannot change anything ------------------------------------------------------------------------------
$page = $boss('admin/?page=settings/backup')[1];
$tok = token_in($page);
check('the admin page carries the token', $tok !== '');
foreach (['classes/Master.php?f=delete_party&id=1', 'classes/Master.php?f=optimize_db', 'classes/Master.php?f=run_depreciation',
    'classes/Master.php?f=clear_error_log', 'classes/Master.php?f=customer_login', 'classes/Users.php?f=delete', 'classes/Users.php?f=save_client',
    'classes/SystemSettings.php?f=update_settings', 'admin/index.php?f=send_test_email', 'classes/UiPrefs.php?f=reset', 'classes/Dashboard.php?f=create'] as $url) {
    check("GET is refused: $url", $boss($url)[0] === 405);
}
check('POST without the token is refused', $boss('classes/Master.php?f=delete_party', ['id' => 1])[0] === 419);
check('nothing was deleted', $c->query("SELECT delete_flag FROM party_list WHERE id=1")->fetch_row()[0] == 0);
check('POST with the token still runs', status_of($boss('classes/Master.php?f=optimize_db', ['csrf_token' => $tok])) === 'success');
$dl = $boss('classes/Master.php?f=backup_db');
check('the backup download link still works', $dl[0] === 200 && str_contains($dl[1], 'CREATE TABLE'));
check('the Redis status read still works', $boss('classes/Master.php?f=get_redis_status')[0] === 200);

// ---- a cash sale over HTTP, through the real page, gate and service ----------------------------------------------
$c->query("DELETE FROM account_list WHERE tenant_id = 1");
\App\Services\ChartProvisioner::provision($c, 1);
$sell = $boss('admin/?page=invoices/manage_invoice')[1];
preg_match('/cashToken = "([a-f0-9]{32})"/', $sell, $ct);
$totals = \App\Services\InvoiceService::computeTotals([['qty' => 2, 'price' => 10, 'discount_pct' => 0, 'tax_rate' => 15]], 'exclusive', 0);
$form = ['csrf_token' => $tok, 'cash_token' => $ct[1] ?? '', 'cash_method' => 'cash', 'party_id' => 'walkin', 'invoice_date' => date('Y-m-d'), 'tax_type' => 'exclusive', 'discount' => '0',
    'item_name' => ['Widget'], 'item_qty' => [2], 'item_price' => [10], 'item_tax_rate' => [15], 'subtotal' => $totals['subtotal'], 'tax_amount' => $totals['tax'], 'total' => $totals['total']];
$sold = json_decode($boss('classes/Master.php?f=cash_sale', $form)[1], true);
check('the invoice form offers a cash sale that runs', str_contains($sell, 'btn_cash_sale') && ($sold['status'] ?? '') === 'success');
check('its receipt page opens (no fiscal signing: the invoice PDF)', $boss('admin/' . ($sold['print_url'] ?? 'missing'))[0] === 302);

// ---- sign-out links ---------------------------------------------------------------------------------------------
$boss('classes/Login.php?f=logout');
check('a sign-out link without the token does nothing', $boss('classes/Master.php?f=get_redis_status')[0] === 200);
preg_match('~classes/Login\.php\?f=logout&csrf_token=([a-f0-9]{64})~', $page, $m);
check('the menu sign-out link carries the token', ($m[1] ?? '') === $tok);
$other = visitor();
$signIn($other, 'boss');
$otherTok = token_in($other('admin/?page=settings/backup')[1]);
$other("classes/Login.php?f=logout&csrf_token=$otherTok");
check('with the token it signs out', $other('classes/Master.php?f=get_redis_status')[0] === 401);

// ---- portals, while active --------------------------------------------------------------------------------------
$cust = visitor();
$t = token_in($cust('portal/login.php')[1]);
check('the customer sign-in form carries a token that works', status_of($cust('classes/Master.php?f=customer_login', ['email' => 'buyer@x.fj', 'password' => 'Right#Pass1', 'csrf_token' => $t])) === 'success');
$emp = visitor();
$t = token_in($emp('portal/employee_login.php')[1]);
check('the employee sign-in form carries a token that works', status_of($emp('classes/Master.php?f=employee_portal_login', ['email' => 'ana@kava.fj', 'password' => 'Right#Pass1', 'csrf_token' => $t])) === 'success');
foreach (['portal/index.php?view_invoice=1', 'portal/index.php?id=1', 'portal/view_invoice.php?id=1'] as $url) {
    $html = $cust($url)[1];
    if (!str_contains($html, 'TAX INVOICE')) continue;
    check("$url heads the invoice with the company's letterhead", str_contains($html, 'Kava Traders Ltd') && str_contains($html, '1 Reef Road') && str_contains($html, 'TIN 99-12345') && !str_contains($html, 'PLATFORM STREET'));
}
check('the printable invoice was checked', str_contains($cust('portal/view_invoice.php?id=1')[1], '1 Reef Road'));
check('API key works while active', $boss('api/v1/parties.php?list=1', null, ["X-API-Key: {$key['key']}"])[0] === 200);
$cust('portal/index.php?action=logout');
check('the customer sign-out needs the token too', $cust('portal/view_invoice.php?id=1')[0] === 200);

// ---- the company is closed --------------------------------------------------------------------------------------
foreach (['status = 0' => 'made inactive', 'status = 1, delete_flag = 1' => 'deleted'] as $set => $what) {
    $c->query("UPDATE tenants SET status = 1, delete_flag = 0 WHERE id = 2");
    $s = visitor(); $signIn($s, 'staff');
    $cu = visitor(); $t = token_in($cu('portal/login.php')[1]);
    $cu('classes/Master.php?f=customer_login', ['email' => 'buyer@x.fj', 'password' => 'Right#Pass1', 'csrf_token' => $t]);
    $em = visitor(); $t = token_in($em('portal/employee_login.php')[1]);
    $em('classes/Master.php?f=employee_portal_login', ['email' => 'ana@kava.fj', 'password' => 'Right#Pass1', 'csrf_token' => $t]);
    $c->query("UPDATE tenants SET $set WHERE id = 2");

    $r = $s('admin/index.php');
    check("$what: an open staff session is refused with a plain message", $r[0] === 403 && str_contains($r[1], 'not active'));
    check("$what: and stays signed out", $s('classes/Master.php?f=get_redis_status')[0] === 401);
    check("$what: an open customer session is refused", $cu('portal/view_invoice.php?id=1')[0] === 403);
    check("$what: an open employee session is refused", $em('portal/employee.php')[0] === 403);
    $r = $signIn(visitor(), 'staff');
    check("$what: staff cannot sign in", status_of($r) === 'failed' && str_contains($r[1], 'not active'));
    foreach (['customer_login' => ['portal/login.php', 'buyer@x.fj'], 'employee_portal_login' => ['portal/employee_login.php', 'ana@kava.fj']] as $f => [$form, $email]) {
        $v = visitor(); $t = token_in($v($form)[1]);
        $r = $v("classes/Master.php?f=$f", ['email' => $email, 'password' => 'Right#Pass1', 'csrf_token' => $t]);
        check("$what: $f is refused", status_of($r) === 'failed' && str_contains($r[1], 'not active'));
    }
    $r = $boss('api/v1/parties.php?list=1', null, ["X-API-Key: {$key['key']}"]);
    check("$what: the API key is refused", $r[0] === 403 && str_contains($r[1], 'not active'));
}
$c->query("UPDATE tenants SET status = 0 WHERE id = 1");
$again = visitor();
check('a super administrator is not locked out of an inactive company', status_of($signIn($again, 'boss')) === 'success' && $boss('classes/Master.php?f=get_redis_status')[0] === 200);
nv_done();
