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

$tenants = $conn->query("SELECT t.id FROM tenants t INNER JOIN vms_settings v ON v.tenant_id = t.id WHERE t.delete_flag = 0 AND t.status = 1 AND v.enabled = 1");
$exit = 0;
foreach ($tenants ? $tenants->fetch_all(MYSQLI_ASSOC) : [] as $t) {
    $res = (new \App\Services\FiscalisationService($conn))->retryPending((int)$t['id']);
    if ($res['signed'] || $res['left']) {
        echo "[fiscal_retry] tenant {$t['id']}: {$res['signed']} signed, {$res['left']} still waiting\n";
    }
    if ($res['left']) {
        $exit = 1;
    }
}
exit($exit);
