<?php
/** A revised quote keeps its number as a new version, can still be edited, and numbers stay unique otherwise. */
require __DIR__ . '/_vms.php';

[$c, $fake, $inv] = vms_world();
$s = new SystemSettings();
$app = \App\Core\Container::getInstance();
$app->singleton(mysqli::class, $c);
$app->singleton(SystemSettings::class, $s);
$save = function (array $o) use ($c, $s) {
    $_POST = $o + ['party_id' => '1', 'order_date' => date('Y-m-d'), 'type' => 'quote', 'status' => 'proforma', 'subtotal' => '10', 'tax_amount' => '1.5', 'discount' => '0', 'total' => '11.5',
        'item_name' => ['Widget'], 'item_desc' => [''], 'item_qty' => ['1'], 'item_price' => ['10'], 'item_tax_rate' => ['15'], 'item_tax_label' => ['A'], 'product_id' => ['']];
    return json_decode((new \App\Services\SalesOrderService($c, $s))->save_sales_order(), true);
};
$row = fn (int $id) => $c->query("SELECT * FROM sales_order_list WHERE id = $id")->fetch_assoc();
$quotes = new \App\Services\QuotationService($c, $s);

$res = $save(['order_no' => 'Q-100']);
check('quote saves: ' . ($res['msg'] ?? ''), ($res['status'] ?? '') === 'success');
$v1 = (int)$c->query('SELECT MAX(id) FROM sales_order_list')->fetch_row()[0];
$r = json_decode($quotes->revise($v1), true);
check('revising makes a new version: ' . ($r['msg'] ?? ''), ($r['status'] ?? '') === 'success');
$v2 = (int)($r['id'] ?? $c->query('SELECT MAX(id) FROM sales_order_list')->fetch_row()[0]);
check('same number, version 2, old one superseded', $row($v2)['order_no'] === 'Q-100' && (int)$row($v2)['version'] === 2 && $row($v1)['status'] === 'superseded');
check('the line keeps its FRCS label', $c->query("SELECT tax_label FROM sales_order_items WHERE sales_order_id = $v2")->fetch_row()[0] === 'A');
$e = $save(['id' => (string)$v2, 'order_no' => 'Q-100']);
check('the new version can be edited: ' . ($e['msg'] ?? ''), ($e['status'] ?? '') === 'success');
$r3 = json_decode($quotes->revise($v2), true);
check('and revised again: ' . ($r3['msg'] ?? ''), ($r3['status'] ?? '') === 'success' && (int)$c->query('SELECT MAX(version) FROM sales_order_list')->fetch_row()[0] === 3);
$d = $save(['order_no' => 'Q-100']);
check('a different order cannot take the number', ($d['status'] ?? '') === 'failed' && str_contains($d['msg'], 'already used'));
