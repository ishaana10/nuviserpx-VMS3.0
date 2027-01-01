<?php
/** Upgrading an install that saved a two-factor choice while it did nothing: it must come out disabled, exactly once. */
require __DIR__ . '/_harness.php';
use App\Database\MigrationRunner;
use App\Database\LegacySchemaCatchup;
use App\Services\TwoFactorService;

[$c] = nv_fresh_db();
$dir = base_app . 'database/migrations';
$s = new TwoFactorService($c);
$stored = fn() => $c->query("SELECT meta_value FROM system_info WHERE meta_field = 'sec_2fa_enforcement'")->fetch_row()[0] ?? null;
$set = function (string $v) use ($c) {
    $c->query("DELETE FROM system_info WHERE meta_field = 'sec_2fa_enforcement'");
    $c->query("INSERT INTO system_info (meta_field, meta_value) VALUES ('sec_2fa_enforcement', '$v')");
};
$upgrade = function () use ($c, $dir) { (new LegacySchemaCatchup($c))->run(); return (new MigrationRunner($c))->run($dir); };

// an install from before two-factor existed, where the old screen saved 'all'
$c->query("DELETE FROM schema_migrations WHERE migration = '073_two_factor.sql'");
$c->query("DELETE FROM system_info WHERE meta_field LIKE 'sec_2fa%'");
$c->query("DROP TABLE IF EXISTS user_two_factor");
$c->query("DROP TABLE IF EXISTS user_two_factor_codes");
$set('all');
check('code deployed, update not yet applied: the old choice is not obeyed', $s->policy() === 'disabled' && $s->requirement(1) === 'none');
check('the update runs', $upgrade() === ['073_two_factor.sql']);
check('and sets the old choice to disabled', $stored() === 'disabled' && $s->policy() === 'disabled');

$set('all');
check('a choice saved after the upgrade is obeyed', $s->policy() === 'all');
$upgrade();
check('and is kept by later start-ups', $stored() === 'all');
$c->query("DELETE FROM schema_migrations WHERE migration = '073_two_factor.sql'");
$upgrade();
check('and even if the update is run a second time', $stored() === 'all');
nv_done();
