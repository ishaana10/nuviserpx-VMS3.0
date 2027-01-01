<?php
/** Start-up authentication, cashier ID, POS serial and version, and no tax rate that FRCS has not sent. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService;
use App\Support\PosIdentity;

[$c, $fake, $inv, $cn] = vms_world();
$s = new SystemSettings();
$app = \App\Core\Container::getInstance();
$app->singleton(mysqli::class, $c);
$app->singleton(SystemSettings::class, $s);
$count = fn (string $t) => (int)$c->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];
$fs = new FiscalisationService($c);

/* ---- rates never read yet: they are read before the sale is accepted, and nothing is accepted on a guess ---- */
$fake->mode = 'down';
$r = vms_invoice($inv, [['Widget', 1, 10, 13]]);
check('with no FRCS rates and FRCS unreachable, the sale is refused: ' . ($r['msg'] ?? ''), ($r['status'] ?? '') === 'failed' && $count('invoice_list') === 0);
$fake->mode = 'ok';

/* ---- start-up check ---- */
$session = [];
$calls = fn () => count(array_filter($fake->calls, fn ($x) => $x[1] === '/api/v3/status'));
$n = $calls();
$out = $fs->startupCheck(1, $session);
check('opening the system authenticates with V-SDC', $out['ran'] && $out['ok'] && $calls() === $n + 1);
$out = $fs->startupCheck(1, $session);
check('and does it once per sign-in', !$out['ran'] && $out['ok'] && $calls() === $n + 1);
$fake->mode = 'cert';
$session = [];
$out = $fs->startupCheck(1, $session);
check('a failed authentication is reported: ' . $out['message'], $out['ran'] && !$out['ok'] && $out['message'] !== '');
$out = $fs->startupCheck(1, $session);
check('a failure is not retried on every page, but is still reported', !$out['ran'] && !$out['ok'] && $out['message'] !== '');
$fake->mode = 'ok';
$session['vms_startup'][1]['at'] -= 301;
$out = $fs->startupCheck(1, $session);
check('it is tried again after five minutes', $out['ran'] && $out['ok']);

/* ---- cashier ID ---- */
$r = vms_invoice($inv, [['Widget', 1, 10, 15]]);
$id = (int)($r['id'] ?? 0);
check('the cashier is sent with a unique ID: ' . ($fake->lastBody()['cashier'] ?? ''), ($fake->lastBody()['cashier'] ?? '') === 'ID 1 A B');
$fake->mode = 'down';
$r = vms_invoice($inv, [['Widget', 1, 10, 15]]);
$queued = (int)($r['id'] ?? 0);
$fake->mode = 'ok';
$c->query("UPDATE fiscal_documents SET next_retry_at = NULL");
(new FiscalisationService($c))->retryPending(1);
check('a sale signed later by the background job keeps its cashier ID', ($fake->lastBody()['cashier'] ?? '') === 'ID 1 A B');

/* ---- credit notes ---- */
$before = $count('credit_notes');
$res = json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $id, 'note_date' => '2026-03-11', 'reason' => 'x',
    'line_desc' => ['Widget'], 'line_qty' => ['1'], 'line_price' => ['5'], 'line_tax' => ['13']]), true);
check('a credit note at a rate FRCS has not sent is refused: ' . ($res['msg'] ?? ''), ($res['status'] ?? '') === 'failed' && $count('credit_notes') === $before);
// FRCS changes its rates; the sale made at 15% can still be refunded at 15%.
$fake->rates = [['name' => 'VAT', 'categoryType' => 0, 'orderId' => 1, 'taxRates' => [['rate' => 12.5, 'label' => 'G']]]];
$fs->refreshTaxRates(1);
$res = json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $id, 'note_date' => '2026-03-11', 'reason' => 'x',
    'line_desc' => ['Widget'], 'line_qty' => ['1'], 'line_price' => ['5'], 'line_tax' => ['15']]), true);
check('a refund at the rate of the original sale is still accepted: ' . ($res['msg'] ?? ''), ($res['status'] ?? '') === 'success');

/* ---- serial number and version ---- */
$v = \App\Support\AppVersion::get('version');
$GLOBALS['conn'] = $c;   // as config.php leaves it for every page
$c->query("UPDATE tenants SET date_created = '2027-01-15 09:00:00' WHERE id = 1");
$c->query("INSERT INTO tenants (id, name, date_created) VALUES (42, 'Later Co', '2027-03-02 09:00:00')");
check('the serial is the month and year the company joined, then its number: ' . PosIdentity::serial(1), PosIdentity::serial(1) === 'NVX-012027-001' && PosIdentity::serial(42) === 'NVX-032027-042');
$line = PosIdentity::line(1);
check('the identity line names the maker, version and serial', str_contains($line, 'Nuvis Technologies') && str_contains($line, $v) && str_contains($line, 'NVX-012027-001'));
$doc = vms_docs($c, 'invoice', $id)[0];
$html = \App\Support\FiscalReceipt::html($doc);
check('the till receipt shows it below the FRCS text', str_contains($html, 'NVX-012027-001') && strpos($html, 'NVX-012027-001') > strrpos($html, '</pre>'));

/* ---- the till receipt keeps the invoice number when the POS Number line carries the accreditation ---- */
putenv('VMS_ACCREDITATION_NO=00/3.2.18');
$r = vms_invoice($inv, [['Widget', 1, 10, 12.5]]);
$no = $one = $c->query('SELECT invoice_no FROM invoice_list WHERE id = ' . (int)$r['id'])->fetch_row()[0];
check('the POS number sent is the accreditation number and version', ($fake->lastBody()['invoiceNumber'] ?? '') === '00/3.2.18');
$html = \App\Support\FiscalReceipt::html(vms_docs($c, 'invoice', (int)$r['id'])[0]);
check('the till receipt shows the invoice number below the FRCS text', str_contains($html, 'Invoice no: ' . $no) && strpos($html, 'Invoice no: ') > strrpos($html, '</pre>'));
