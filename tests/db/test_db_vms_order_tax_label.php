<?php
/** A sales order line can name its FRCS tax label: it is saved, signed on the pro forma and carried to the invoice. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService;

[$c, $fake, $inv] = vms_world();
$fake->rates = [['name' => 'VAT', 'categoryType' => 0, 'orderId' => 1, 'taxRates' => [['rate' => 15, 'label' => 'A']]],
                ['name' => 'Zero', 'categoryType' => 0, 'orderId' => 2, 'taxRates' => [['rate' => 0, 'label' => 'B'], ['rate' => 0, 'label' => 'C']]]];
$fs = new FiscalisationService($c, 1, 'Ana');

$_POST = [];
$svc = new \App\Services\SalesOrderService($c, new SystemSettings());
$save = function (array $labels) use ($svc) {
    $_POST = ['party_id' => '1', 'order_date' => date('Y-m-d'), 'type' => 'proforma', 'status' => 'proforma', 'subtotal' => '10', 'tax_amount' => '0', 'discount' => '0', 'total' => '10',
        'item_name' => ['Export item'], 'item_desc' => [''], 'item_qty' => ['1'], 'item_price' => ['10'], 'item_tax_rate' => ['0'], 'product_id' => ['']] + $labels;
    return json_decode($svc->save_sales_order(), true);
};
$res = $save(['item_tax_label' => ['C']]);
check('order saves: ' . ($res['msg'] ?? ''), ($res['status'] ?? '') === 'success');
$oid = (int)$c->query('SELECT MAX(id) FROM sales_order_list')->fetch_row()[0];
$label = fn (int $o) => $c->query("SELECT tax_label FROM sales_order_items WHERE sales_order_id = $o")->fetch_row()[0] ?? null;
check('the chosen label is stored on the order line', $label($oid) === 'C');
$p = $fs->signProforma(1, $oid);
check('the pro forma signs with the chosen label', is_array($p) && $p['status'] === 'signed' && ($fake->lastBody()['items'][0]['labels'] ?? null) === ['C']);

$app = \App\Core\Container::getInstance();   // the one the order service uses
$app->singleton(\App\Services\InvoiceService::class, $inv);
$app->singleton(mysqli::class, $c);             // for the services the container builds itself
$app->singleton(SystemSettings::class, new SystemSettings());
$ok = (new \App\Services\SalesOrderService($c, new SystemSettings()))->confirm_sales_order_internal($oid);
$iid = (int)$c->query('SELECT invoice_id FROM sales_order_list WHERE id = ' . $oid)->fetch_row()[0];
check('confirming carries the label to the invoice line', $ok && ($c->query("SELECT tax_label FROM invoice_items WHERE invoice_id = $iid")->fetch_row()[0] ?? null) === 'C');
check('and the sale is signed with it', ($fake->lastBody()['items'][0]['labels'] ?? null) === ['C'] && $fake->lastBody()['invoiceType'] === 0);

/* ---- billed from delivery notes ---- */
$res = $save(['item_tax_label' => ['C']]);
$d = (int)$c->query('SELECT MAX(id) FROM sales_order_list')->fetch_row()[0];
$dn = new \App\Services\DeliveryService($c, new SystemSettings());
$a = json_decode($dn->confirmForDelivery($d), true);
$line = (int)$c->query("SELECT id FROM sales_order_items WHERE sales_order_id = $d")->fetch_row()[0];
$b = json_decode($dn->createDelivery(['order_id' => (string)$d, 'delivery_date' => date('Y-m-d'), 'warehouse_id' => '', 'notes' => '', 'qty' => [$line => '1']]), true);
$x = json_decode($dn->invoiceDelivered($d), true);
$iid = (int)($x['id'] ?? 0);
check('delivered goods are invoiced: ' . ($a['msg'] ?? '') . ' | ' . ($b['msg'] ?? '') . ' | ' . ($x['msg'] ?? ''), $iid > 0);
check('the label reaches that invoice line', ($c->query("SELECT tax_label FROM invoice_items WHERE invoice_id = $iid")->fetch_row()[0] ?? null) === 'C');
check('and it is signed with it', ($fake->lastBody()['items'][0]['labels'] ?? null) === ['C'] && $fake->lastBody()['invoiceType'] === 0);
