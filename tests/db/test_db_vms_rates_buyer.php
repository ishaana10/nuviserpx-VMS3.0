<?php
/** Rates FRCS does not have cannot be entered, and the buyer's TIN and cost centre can be given at the sale. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService;

[$c, $fake, $inv] = vms_world();
$s = new SystemSettings();
$app = \App\Core\Container::getInstance();
$app->singleton(mysqli::class, $c);
$app->singleton(SystemSettings::class, $s);
$count = fn (string $t) => (int)$c->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];
$one = fn (string $sql) => $c->query($sql)->fetch_assoc();

/* ---- rates ---- */
check('FRCS rates are read', (new FiscalisationService($c))->refreshTaxRates(1) === null);
$r = vms_invoice($inv, [['Widget', 1, 10, 13]]);
check('an invoice at a rate FRCS does not have is refused: ' . ($r['msg'] ?? ''), ($r['status'] ?? '') === 'failed' && str_contains($r['msg'], '13') && $count('invoice_list') === 0);
$r = vms_invoice($inv, [['Widget', 1, 10, 13]], ['status' => 'draft']);
check('nor saved as a draft', ($r['status'] ?? '') === 'failed' && $count('invoice_list') === 0);
$r = vms_invoice($inv, [['Widget', 1, 10, 15]]);
check('a rate FRCS has is accepted', ($r['status'] ?? '') === 'success');
$_POST = ['party_id' => '1', 'order_date' => date('Y-m-d'), 'type' => 'proforma', 'status' => 'proforma', 'subtotal' => '10', 'tax_amount' => '1.3', 'discount' => '0', 'total' => '11.3',
    'item_name' => ['Widget'], 'item_desc' => [''], 'item_qty' => ['1'], 'item_price' => ['10'], 'item_tax_rate' => ['13'], 'product_id' => ['']];
$o = json_decode((new \App\Services\SalesOrderService($c, $s))->save_sales_order(), true);
check('a sales order at that rate is refused too: ' . ($o['msg'] ?? ''), ($o['status'] ?? '') === 'failed' && $count('sales_order_list') === 0);
$tax = new \App\Services\TaxService($c, $s);
$t = json_decode($tax->saveCode(['name' => 'Odd', 'rate' => '13', 'applies_to' => 'sale']), true);
check('a sales tax code at that rate is refused: ' . ($t['msg'] ?? ''), ($t['status'] ?? '') === 'failed');
$t = json_decode($tax->saveCode(['name' => 'Odd purchase', 'rate' => '13', 'applies_to' => 'purchase']), true);
check('a purchase code may have any rate', ($t['status'] ?? '') === 'success');

/* ---- buyer ---- */
$r = vms_invoice($inv, [['Widget', 1, 10, 15]], ['buyer_tin' => '99-11111-0-1', 'buyer_cost_center' => 'PO-77']);
$body = $fake->lastBody();
check('the TIN entered at the sale and the cost centre are signed', ($r['status'] ?? '') === 'success' && ($body['buyerId'] ?? '') === '99-11111-0-1' && ($body['buyerCostCenterId'] ?? '') === 'PO-77');
$saved = $one('SELECT buyer_tin, buyer_cost_center FROM invoice_list WHERE id = ' . (int)$r['id']);
check('and kept on the invoice', $saved === ['buyer_tin' => '99-11111-0-1', 'buyer_cost_center' => 'PO-77']);
$r = vms_invoice($inv, [['Widget', 1, 10, 15]]);
check('left empty, the customer TIN is used and no cost centre sent', ($fake->lastBody()['buyerId'] ?? '') === '50-12345-0-1' && !isset($fake->lastBody()['buyerCostCenterId']));
$c->query("INSERT INTO party_list (id,tenant_id,party_code,name,type) VALUES (2,1,'C2','Walk-in','customer')");
$n = $count('invoice_list');
$r = vms_invoice($inv, [['Widget', 1, 10, 15]], ['party_id' => '2', 'buyer_cost_center' => 'PO-77']);
check('a cost centre without any TIN is refused: ' . ($r['msg'] ?? ''), ($r['status'] ?? '') === 'failed' && $count('invoice_list') === $n);
$r = vms_invoice($inv, [['Widget', 1, 10, 15]], ['buyer_tin' => str_repeat('1', 21)]);
check('a TIN over 20 characters is refused', ($r['status'] ?? '') === 'failed' && $count('invoice_list') === $n);
