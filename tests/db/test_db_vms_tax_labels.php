<?php
// Which FRCS label a line is signed with, including exempt against zero-rated, and tax amounts.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
[$c, $f, $inv] = vms_world();
$fs = new FiscalisationService($c);
$f->rates = [['name' => 'VAT', 'categoryType' => 0, 'taxRates' => [['rate' => 15, 'label' => 'A']]],
             ['name' => 'Zero', 'categoryType' => 0, 'taxRates' => [['rate' => 0, 'label' => 'B']]],
             ['name' => 'Exempt', 'categoryType' => 0, 'taxRates' => [['rate' => 0, 'label' => 'E']]],
             ['name' => 'Levy', 'categoryType' => 2, 'taxRates' => [['rate' => 15, 'label' => 'L']]]];
check('the only percentage label at 15% is used (a per-quantity 15 is ignored)', $fs->labelForRate(1, 15.0) === 'A');
check('two 0% labels and no mapping: refused, not guessed', is_array($fs->labelForRate(1, 0.0)));
check('an unknown rate is refused', is_array($fs->labelForRate(1, 9.0)));
$c->query("DELETE FROM tax_codes WHERE tenant_id=1");
$code = fn (string $n, float $r, ?string $l) => $c->query("INSERT INTO tax_codes (tenant_id,name,rate,applies_to,fiscal_label) VALUES (1,'$n',$r,'sale'," . ($l ? "'$l'" : 'NULL') . ")");
$code('Exempt', 0, 'E');
check('a mapped 0% code uses its label', $fs->labelForRate(1, 0.0) === 'E');
$code('Zero rated', 0, null);
$x = $fs->labelForRate(1, 0.0);
check('an unmapped second 0% code is not silently signed with the other code\'s label (got ' . json_encode($x) . ')', is_array($x));
$c->query("UPDATE tax_codes SET fiscal_label='B' WHERE name='Zero rated'");
$r = vms_invoice($inv, [['zero rated export', 1, 10, 0]], ['item_tax_label' => [0 => 'B']]); $i = (int)$r['id'];
check('a company with both exempt and zero-rated codes can still sign a 0% sale (' . (vms_docs($c, 'invoice', $i)[0]['error_message'] ?? '') . ')', (vms_docs($c, 'invoice', $i)[0]['status'] ?? '') === 'signed');
$code('Wrong', 15, 'B');
check('a mapping that contradicts the FRCS rate is refused', is_array($fs->labelForRate(1, 15.0)));
$c->query("DELETE FROM tax_codes WHERE tenant_id=1");

// "No tax" invoices keep the typed rate on the line: no VAT is charged, so none may be signed.
$f->rates = [$f->rates[0], $f->rates[1]];
$fs->refreshTaxRates(1);
$r = vms_invoice($inv, [['untaxed', 1, 100, 15]], ['tax_type' => 'none']);
$b = $f->lastBody();
check("a 'no tax' invoice is not signed with the 15% label (got " . json_encode($b['items'][0]['labels'] ?? null) . ')', $r['status'] === 'success' && ($b['items'][0]['labels'] ?? []) !== ['A']);

// A discount after tax would leave the books' VAT above what FRCS signs (R26), so it is refused.
$r = vms_invoice($inv, [['w', 1, 100, 15]], ['discount' => 23]);
check('a whole-invoice discount on a taxed invoice is refused while signing is on', $r['status'] === 'failed');

// Rates change at FRCS: the cached labels must be re-read.
$f->rates = [['name' => 'VAT', 'categoryType' => 0, 'taxRates' => [['rate' => 12.5, 'label' => 'A']]]];
$c->query('UPDATE vms_settings SET tax_rates_at = NOW() - INTERVAL 1 DAY WHERE tenant_id = 1');
$r = vms_invoice($inv, [['new rate', 1, 100, 12.5]]); $i = (int)$r['id'];
check('a new FRCS rate is picked up without a manual refresh (' . (vms_docs($c, 'invoice', $i)[0]['error_message'] ?? '') . ')', (vms_docs($c, 'invoice', $i)[0]['status'] ?? '') === 'signed');
nv_done();
