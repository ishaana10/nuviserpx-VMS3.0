<?php
/** Sales import from CSV: checked first, posted through the invoice service, signed once, never twice. */
require __DIR__ . '/_vms.php';
date_default_timezone_set('Pacific/Fiji');

use App\Services\SalesImportService;

class NoCreateSettings extends SystemSettings {
    public function can_access($p) { return $p !== 'invoices_create'; }
}

[$c, $fake] = vms_world();
$s = new SystemSettings();
$imp = new SalesImportService($c, $s);
$count = fn (string $t) => (int)$c->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];
$c->query("INSERT IGNORE INTO tenants (id, name) VALUES (2,'Other Co')");
$c->query("INSERT INTO product_list (tenant_id, product_code, name, stock_quantity) VALUES (1,'W1','Widget',100), (1,'B1','Bread',100), (2,'OTHER','Their thing',5)");
$c->query("INSERT INTO party_list (id,tenant_id,party_code,name,type) VALUES (9,2,'C9','Theirs','customer')");
$head = "sale_ref,article,quantity,price,tax_rate,customer,payment_type,date\n";
$good = $head . "S1,W1,2,11.50,15,,cash,2026-03-10\nS1,B1,1,3.00,0,,,\nS2,w1,1,11.50,15,C1,card,10/03/2026\n";
$status = fn (array $r) => array_column($r['sales'], 'status', 'ref');

$dry = $imp->run($good, 'inclusive', true);
check('a preview finds the sales and saves nothing', $dry['fatal'] === null && $status($dry) === ['S1' => 'new', 'S2' => 'new'] && $count('invoice_list') === 0 && $count('sales_imports') === 0 && $fake->signCount === 0);
check('the preview totals the sale', abs($dry['sales'][0]['total'] - 26.0) < 0.001);

$bad = $imp->run($head . "E1,NOPE,1,5,15,,,\nE2,OTHER,1,5,15,,,\nE3,W1,0,5,15,,,\nE4,W1,1,abc,15,,,\nE5,W1,1,5,15,C9,,\nE6,W1,1,5,15,,barter,\nE7,W1,1,5,15,,,2999-01-01\nE8,W1,1,5,15,,cash,\nE8,W1,1,5,15,,card,\n,W1,1,5,15,,,\nE9,W1,500,5,15,,,\nOK,W1,1,5,15,,,\n", 'inclusive', true);
$st = $status($bad);
check('each problem is reported and a good sale still passes', $bad['counts']['error'] === 9 && $st['E9'] === 'new' && $st['OK'] === 'new');
check('another company\'s product and customer are not found', $st['E2'] === 'error' && $st['E5'] === 'error');
check('the row says what is wrong', str_contains($bad['sales'][0]['lines'][0]['messages'][0], 'No product'));
check('a missing column stops the file', $imp->run("sale_ref,article\nA,W1\n", 'inclusive', true)['fatal'] !== null);
check('too many lines stops the file', $imp->run($head . str_repeat("A,W1,1,1,15,,,\n", 1001), 'inclusive', true)['fatal'] !== null);
check('a price mode is required', $imp->run($good, '', true)['fatal'] !== null);
$up = json_decode((new SalesImportService($c, new NoCreateSettings()))->upload(null, []), true);
check('without the right to create invoices nothing happens', $up['status'] === 'failed' && str_contains($up['msg'], 'permission'));

$r = $imp->run($good, 'inclusive', false);
check('both sales are invoiced', $status($r) === ['S1' => 'created', 'S2' => 'created'] && $count('invoice_list') === 2);
check('and signed once each', $fake->signCount === 2 && $count('fiscal_documents') === 2);
$posts = $fake->posts();
check('with the payment type given', $posts[0][3]['payment'][0]['paymentType'] === 1 && $posts[1][3]['payment'][0]['paymentType'] === 2);
check('and the items as in the file', vms_sum($posts[0][3]) === 26.0 && $posts[0][3]['items'][0]['labels'] === ['A'] && $posts[0][3]['items'][1]['labels'] === ['B']);
check('the ledger has each invoice', (int)$c->query("SELECT COUNT(*) FROM invoice_list i JOIN journal_entries j ON j.id = i.journal_id WHERE j.status = 'posted'")->fetch_row()[0] === 2);
check('the lines name their products', (int)$c->query('SELECT COUNT(*) FROM invoice_items WHERE product_id IS NOT NULL')->fetch_row()[0] === 3);

$again = $imp->run($good, 'inclusive', false);
check('the same file again changes nothing', $status($again) === ['S1' => 'exists', 'S2' => 'exists'] && $count('invoice_list') === 2 && $fake->signCount === 2);
$changed = $imp->run($head . "s1,W1,5,11.50,15,,cash,2026-03-10\n", 'inclusive', false);
check('a used reference with other details is refused', $changed['sales'][0]['status'] === 'error' && $count('invoice_list') === 2);

// An interrupted import: the invoice was made but the reference was not linked, or nothing was made.
$c->query("UPDATE sales_imports SET invoice_id = NULL WHERE sale_ref = 'S1'");
$c->query("INSERT INTO sales_imports (tenant_id, sale_ref, content_hash) VALUES (1, 'S3', 'x')");
$rec = $imp->run($good . "S3,W1,1,11.50,15,,,\n", 'inclusive', false);
check('a half-finished import is settled without a second invoice', $status($rec) === ['S1' => 'exists', 'S2' => 'exists', 'S3' => 'created'] && $count('invoice_list') === 3 && $fake->signCount === 3);

// Out of time: nothing more is started, and the same file carries on.
$more = $head . "T1,W1,1,11.50,15,,,\nT2,W1,1,11.50,15,,,\n";
$none = $imp->run($more, 'inclusive', false, 0);
check('out of time starts nothing', $status($none) === ['T1' => 'not_done', 'T2' => 'not_done'] && $count('invoice_list') === 3);
$fake->mode = 'down';
$q = $imp->run($more, 'inclusive', false);
check('with FRCS down the sales are invoiced and queued', $status($q) === ['T1' => 'created', 'T2' => 'created'] && (int)$c->query("SELECT COUNT(*) FROM fiscal_documents WHERE status = 'failed'")->fetch_row()[0] === 2);
$fake->mode = 'ok';
$imp->run($more, 'inclusive', false);
check('importing again does not sign them a second time', $count('invoice_list') === 5 && $fake->signCount === 3);

// VAT added on top, default tax, barcode.
$c->query("UPDATE tax_codes SET is_default = 0 WHERE tenant_id = 1");
$c->query("INSERT INTO tax_codes (tenant_id, name, rate, applies_to, is_default) VALUES (1,'Std',15,'sale',1)");
$c->query("UPDATE product_list SET barcode = '9400000000017' WHERE tenant_id = 1 AND product_code = 'B1'");
$g = $imp->run($head . "G1,9400000000017,1,3.00,0,,,\n", 'inclusive', false);
check('a barcode finds the product, and its GTIN goes to FRCS', $g['sales'][0]['status'] === 'created' && ($fake->lastBody()['items'][0]['gtin'] ?? '') === '9400000000017');
$x = $imp->run("ref,sku,qty,price\nX1,W1,1,10\n", 'exclusive', false);
check('a blank tax rate takes the default and VAT is added', $x['sales'][0]['status'] === 'created' && abs($x['sales'][0]['total'] - 11.5) < 0.001);
nv_done();
