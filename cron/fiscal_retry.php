<?php
/**
 * Nuvis ERPX - FRCS fiscal signing retry.
 *
 * For every company that has switched fiscal signing on, tries again to sign anything FRCS has not signed yet. A request
 * FRCS may already have received is looked up before it is sent again, so it is safe to run often:
 *
 *     0,5,10,15,20,25,30,35,40,45,50,55 * * * * php /path/to/nuviserpx/cron/fiscal_retry.php >> /var/log/erpx_fiscal.log 2>&1
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

require_once(dirname(__DIR__) . '/initialize.php');
require_once(dirname(__DIR__) . '/classes/DBConnection.php');
require_once(dirname(__DIR__) . '/classes/SystemSettings.php');

if (!\App\Support\Features::vms()) {
    exit(0);
}
$conn = $_settings->conn;
if (!$conn) {
    fwrite(STDERR, "[fiscal_retry] No database connection.\n");
    exit(1);
}

// One run at a time: a slow FRCS must not stack runs on top of each other.
$lock = $conn->query("SELECT GET_LOCK(CONCAT('fiscal_retry:', DATABASE()), 0)");
if (!$lock || (int)$lock->fetch_row()[0] !== 1) {
    exit(0);
}
// The company served longest ago goes first, and each gets its own share of time, so one cannot starve the rest.
$tenants = $conn->query("SELECT t.id FROM tenants t INNER JOIN vms_settings v ON v.tenant_id = t.id WHERE t.delete_flag = 0 AND t.status = 1 AND v.enabled = 1 ORDER BY v.queue_run_at, t.id");
$end = time() + 240;
$exit = 0;
foreach ($tenants ? $tenants->fetch_all(MYSQLI_ASSOC) : [] as $t) {
    if (time() >= $end) {
        break;
    }
    $conn->query('UPDATE vms_settings SET queue_run_at = NOW(), updated_at = updated_at WHERE tenant_id = ' . (int)$t['id']);
    try {
        $fiscal = new \App\Services\FiscalisationService($conn);
        // Keep FRCS's tax rates current even on days with no sales.
        $at = $conn->query('SELECT tax_rates_at < NOW() - INTERVAL 1 HOUR OR tax_rates_at IS NULL FROM vms_settings WHERE tenant_id = ' . (int)$t['id']);
        if ($at && (int)($at->fetch_row()[0] ?? 0) === 1 && ($why = $fiscal->refreshTaxRates((int)$t['id'])) !== null) {
            error_log('[fiscal_retry] tenant ' . (int)$t['id'] . ': tax rates not refreshed: ' . $why);
        }
        $res = $fiscal->retryPending((int)$t['id'], 50, min($end, time() + 45));
        if ($res['signed'] || $res['left']) {
            echo "[fiscal_retry] tenant {$t['id']}: {$res['signed']} signed, {$res['left']} still waiting\n";
        }
        if ($res['left']) {
            $exit = 1;
        }
    } catch (\Throwable $e) {   // one company's fault must not stop the others
        error_log('[fiscal_retry] tenant ' . (int)$t['id'] . ': ' . $e->getMessage());
        $exit = 1;
    }
}
exit($exit);
