<?php
// The order, journal and account forms offer the company's default tax rate, and a line or account saved at another
// rate keeps it.
require __DIR__ . '/_harness.php';

class SystemSettings {
    public function active_tenant_id() { return 1; }
    public function userdata($k = '') { return ['id' => 1, 'type' => 1][$k] ?? null; }
    public function can_access($k) { return true; }
    public function is_super_admin() { return true; }
    public function info($k = '') { return null; }
    public function base_currency($t = null) { return 'FJD'; }
    public function currency_tag() { return ' (FJD)'; }
    public function set_flashdata(...$a) {}
    public function chk_flashdata($k = '') { return false; }
}
[$c, $db] = nv_fresh_db();
(new \App\Database\LegacySchemaCatchup($c))->run();
$c->query("INSERT INTO users (id, firstname, lastname, username, password) VALUES (1,'A','B','u','x')");
\App\Services\ChartProvisioner::provision($c, 1);
$_SESSION['userdata'] = ['id' => 1, 'type' => 1, 'login_type' => 1];
(new \App\Services\TaxService($c, new SystemSettings()))->codes();   // the standard codes: 12.5%

$render = function (string $file, array $get = []) use ($c) {
    if (!defined('base_url')) define('base_url', '/');
    $_GET = $get; $conn = $c; $_settings = new SystemSettings();
    // The pages load config.php themselves; here the connection and settings are already provided.
    $code = str_replace(["require_once(__DIR__ . '/../../config.php');", "require_once('../../config.php');"], '', file_get_contents(base_app . $file));
    $tmp = dirname(base_app . $file) . '/.render_' . getmypid() . '.php';
    file_put_contents($tmp, $code);
    register_shutdown_function(fn () => is_file($tmp) && unlink($tmp));
    ob_start();
    include $tmp;
    unlink($tmp);
    return (string)ob_get_clean();
};

foreach (['admin/sales_orders/manage_order.php', 'admin/purchases/manage_po.php'] as $file) {
    $h = $render($file);
    check("$file starts lines at 12.5%", substr_count($h, 'value="12.50"') >= 2 && !str_contains($h, '15.00'));
}

$g = (int)$c->query("SELECT id FROM group_list ORDER BY id LIMIT 1")->fetch_row()[0];
$a = (int)$c->query("SELECT id FROM account_list WHERE tenant_id = 1 AND delete_flag = 0 LIMIT 1")->fetch_row()[0];
$c->query("INSERT INTO journal_entries (id, tenant_id, code, journal_date, description, status, user_id) VALUES (1,1,'J1','2026-01-10','old','posted',1)");
$c->query("INSERT INTO journal_items (journal_id, account_id, group_id, entry_side, amount, tax_rate) VALUES (1,$a,$g,'1',115,'VAT on Income (15%)')");
$h = $render('admin/journals/manage_journal.php', ['id' => '1']);   // once: the page declares functions
check('new journal lines offer VAT at 12.5%', str_contains($h, '<option>VAT on Income (12.5%)</option>') && str_contains($h, '<option>VAT on Expenses (12.5%)</option>'));
check('a line saved at 15% stays at 15%', (bool)preg_match('/<option selected\s*>VAT on Income \(15%\)<\/option>/', $h));

$h = $render('admin/accounts/manage_account.php');
check('a new account offers VAT at 12.5%', str_contains($h, 'VAT on Sales (12.5%)') && !str_contains($h, '(15%)'));
$c->query("UPDATE account_list SET tax_rate = 'VAT on Sales (15%)' WHERE id = $a");
$h = $render('admin/accounts/manage_account.php', ['id' => (string)$a]);
check('an account saved at 15% keeps it', (bool)preg_match('/value="VAT on Sales \(15%\)" selected/', $h));
nv_done();
