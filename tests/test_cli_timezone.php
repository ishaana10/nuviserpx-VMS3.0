<?php
// A command-line script that only loads initialize.php must run on the same time zone as the website.
$root = dirname(__DIR__);
$out = shell_exec('php -d date.timezone=UTC -r ' . escapeshellarg('require ' . var_export($root . '/initialize.php', true) . '; echo date("P");'));
$ok = trim((string)$out) === '+12:00';
echo ($ok ? 'PASS' : 'FAIL') . " - cron scripts run on Fiji time (got " . trim((string)$out) . ")\n";
exit($ok ? 0 : 1);
