<?php
// FRCS POS number = accreditation number / software version, on every fiscal document.
require __DIR__ . '/../vendor/autoload.php';
use App\Services\VmsSettingsService;
use App\Support\AppVersion;

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail) { echo ($ok ? 'PASS' : 'FAIL') . " - $name\n"; if (!$ok) { $fail++; } };
$v = AppVersion::get('version');

putenv('VMS_ACCREDITATION_NO');
$check('before accreditation, a blank setting sends the ERP number', VmsSettingsService::posNumber('', 'INV-1') === 'INV-1');
$check('before accreditation, the typed POS number is still used', VmsSettingsService::posNumber('TEST-1', 'INV-1') === 'TEST-1');
putenv('VMS_ACCREDITATION_NO= 80 ');
$check('the accreditation number is joined to the software version', VmsSettingsService::posNumber('', 'INV-1') === "80/$v");
$check('the server setting wins over a company\'s typed value', VmsSettingsService::posNumber('TEST-1', 'INV-1') === "80/$v");
putenv('VMS_ACCREDITATION_NO=80/3.0.0');
$check('a number given with its version is sent as it is', VmsSettingsService::posNumber('', 'INV-1') === '80/3.0.0');

exit($fail ? 1 : 0);
