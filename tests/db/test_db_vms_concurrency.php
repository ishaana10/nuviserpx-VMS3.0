<?php
// Two processes signing the same invoice at once must produce one fiscal invoice.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
if (!function_exists('pcntl_fork')) { echo "SKIP - no pcntl\n"; exit(0); }
[$c, $f, $inv, , $db] = vms_world();
putenv('VMS_ENABLED'); $i = (int)vms_invoice($inv, [['x', 1, 100, 15]])['id']; putenv('VMS_ENABLED=1');
(new FiscalisationService($c))->refreshTaxRates(1);
$log = tempnam(sys_get_temp_dir(), 'nvc');
$kids = [];
for ($k = 0; $k < 4; $k++) {
    if (($pid = pcntl_fork()) === 0) {
        $m = new mysqli(...array_merge(nv_db_server(), [$db]));
        FiscalisationService::$transport = function (...$a) use ($f, $log) { if ($a[0] === 'POST') { file_put_contents($log, "p\n", FILE_APPEND); usleep(400000); } return $f(...$a); };
        (new FiscalisationService($m))->signInvoice(1, $i);
        posix_kill(getmypid(), SIGKILL);   // skip the parent's shutdown handlers (they drop the database)
    }
    $kids[] = $pid;
}
foreach ($kids as $pid) pcntl_waitpid($pid, $st);
$c2 = new mysqli(...array_merge(nv_db_server(), [$db]));
$posts = count(file($log)); unlink($log);
check("four at once send one request (sent $posts)", $posts === 1);
check('one signed record', (int)$c2->query("SELECT COUNT(*) FROM fiscal_documents WHERE source_id=$i AND status='signed'")->fetch_row()[0] === 1);
nv_done();
