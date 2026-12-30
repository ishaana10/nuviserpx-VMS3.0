<?php
/**
 * FRCS VMS is off by default: nothing for it appears in the menus, settings screens or request handlers, even for
 * the developer, until the server sets VMS_ENABLED=1.
 *
 * Run: php tests/test_vms_not_in_release.php
 */
require_once(__DIR__ . '/../vendor/autoload.php');
putenv('VMS_ENABLED');   // test the default
if (!defined('base_url')) define('base_url', 'http://localhost/');
if (!defined('base_app')) define('base_app', dirname(__DIR__) . '/');
$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " - $name\n"; if (!$ok) $fail++; }

class Stub {
    public function userdata($f = '') { return $f === 'type' ? 1 : null; }
    public function is_super_admin() { return true; }
    public function can_access($k) { return true; }
    public function info($k = '') { return ''; }
    public function csrf_token() { return 't'; }
}
function render(string $rel): string {
    $_settings = new Stub(); $conn = null;
    ob_start();
    include dirname(__DIR__) . '/' . $rel;
    return ob_get_clean();
}
check('the feature switch exists and is off', class_exists('App\Support\Features') && \App\Support\Features::vms() === false);
$s = render('admin/inc/menus/10_settings.php');
check('no VMS entry in the Settings menu', stripos($s, 'vms') === false);
check('no Developer menu entry for the VMS inspector', stripos(render('admin/inc/menus/11_developer.php'), 'vms') === false);
$si = file_get_contents(dirname(__DIR__) . '/admin/system_info/index.php');
check('System & Branding has no VMS card or link', stripos($si, 'vms') === false);
$m = file_get_contents(dirname(__DIR__) . '/classes/Master.php');
check('every VMS action refuses while the feature is off', substr_count($m, 'Features::vms()') >= 4);
$idx = file_get_contents(dirname(__DIR__) . '/admin/index.php');
check('the VMS page is not served by direct URL', strpos($idx, 'Features::pageAvailable') !== false);
check('page helper blocks the VMS page', !\App\Support\Features::pageAvailable('settings/vms_settings') && \App\Support\Features::pageAvailable('settings/currencies'));
check('the old simulator is gone', !is_file(dirname(__DIR__) . '/admin/developer/vms_inspector.php') && strpos($m, 'simulate_vms') === false);
check('the developer guide does not point at the VMS inspector', stripos(file_get_contents(dirname(__DIR__) . '/admin/developer/dev_guide.php'), 'vms') === false);
exit($fail ? 1 : 0);
