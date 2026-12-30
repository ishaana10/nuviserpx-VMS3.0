<?php
/** Split payment on one sale (signed request, ledger, refunds, copies) and GTIN barcodes (products, CSV import, fiscal items). */
require __DIR__ . '/_vms.php';

use App\Services\CashSaleService;
use App\Services\FiscalisationService;
use App\Services\ImportService;
use App\Services\InventoryService;

[$c, $fake, $inv, $cn] = vms_world();
$s = new SystemSettings();
$row = fn (string $sql) => $c->query($sql)->fetch_assoc();
$count = fn (string $t) => (int)$c->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];
$pays = fn () => array_map(fn ($p) => [$p['paymentType'], round((float)$p['amount'], 2)], $fake->lastBody()['payment'] ?? []);
$sum = fn () => round(array_sum(array_column($fake->lastBody()['payment'] ?? [], 'amount')), 2);
$split = fn (array $t, array $a) => ['fiscal_payment_type' => 'split', 'payment_split_type' => $t, 'payment_split_amount' => $a];

/* Barcodes on products */
$items = new InventoryService($c, $s);
$save = fn (array $p) => json_decode($items->saveProduct($p), true);
$a = $save(['product_code' => 'W1', 'name' => 'Widget', 'selling_price' => '10', 'barcode' => '09400000000016', 'is_tracked' => '0']);
check('a product saves with a barcode', ($a['status'] ?? '') === 'success');
$pid = (int)$row("SELECT id FROM product_list WHERE product_code = 'W1'")['id'];
check('short, long and lettered barcodes are refused', $save(['product_code' => 'X1', 'name' => 'X', 'barcode' => '1234567'])['status'] === 'failed'
    && $save(['product_code' => 'X1', 'name' => 'X', 'barcode' => '123456789012345'])['status'] === 'failed' && $save(['product_code' => 'X1', 'name' => 'X', 'barcode' => "12345678'"])['status'] === 'failed');
check('a barcode cannot be used twice', $save(['product_code' => 'W2', 'name' => 'Other', 'barcode' => '09400000000016'])['status'] === 'failed');
$save(['id' => (string)$pid, 'product_code' => 'W1', 'name' => 'Widget', 'selling_price' => '10']);
check('a save without the field keeps the barcode', $row("SELECT barcode FROM product_list WHERE id = $pid")['barcode'] === '09400000000016');

/* CSV import */
$imp = new ImportService($c, $s);
$r = $imp->run('products', "code,name,gtin\nC1,Cable,96385074\nC2,Bad,12AB\nC3,Clash,09400000000016\nC4,Twin,96385074\n", 'skip', true);
check('the import preview finds bad and repeated barcodes', $r['counts']['new'] === 1 && $r['counts']['error'] === 3);
$imp->run('products', "code,name,barcode\nC1,Cable,96385074\n", 'skip', false);
check('the barcode is imported', $row("SELECT barcode FROM product_list WHERE product_code = 'C1'")['barcode'] === '96385074');
$imp->run('products', "code,name,barcode\nC1,Cable 2m,\n", 'update', false);
check('a blank cell keeps the barcode on update', $row("SELECT barcode, name FROM product_list WHERE product_code = 'C1'") === ['barcode' => '96385074', 'name' => 'Cable 2m']);
$c->query("INSERT INTO tenants (id, tenant_code, name) VALUES (2, 'T2', 'Other Co')");
$c->query("INSERT INTO product_list (tenant_id, product_code, name, barcode) VALUES (2, 'T2', 'Theirs', '55555555')");
check('another company\'s barcode does not clash', $save(['product_code' => 'W3', 'name' => 'Mine', 'barcode' => '55555555'])['status'] === 'success');

/* gtin in the fiscal items */
$made = vms_invoice($inv, [['Widget', 1, 10, 15], ['Loose', 1, 5, 15]], ['product_id' => [(string)$pid, '']]);
$body = $fake->lastBody();
check('the item with a barcode is sent with gtin', ($made['status'] ?? '') === 'success' && ($body['items'][0]['gtin'] ?? '') === '09400000000016' && !isset($body['items'][1]['gtin']));
$theirs = (int)$row("SELECT id FROM product_list WHERE tenant_id = 2")['id'];
vms_invoice($inv, [['Theirs', 1, 10, 15]], ['product_id' => [(string)$theirs]]);
check('another company\'s product gives no gtin', !isset($fake->lastBody()['items'][0]['gtin']));

/* Split payment on the invoice form */
$n = $count('invoice_list');
$j = $count('journal_entries');
$signs = $fake->signCount;
foreach ([
    'short' => $split(['cash', 'card'], ['10', '12']),
    'over' => $split(['cash', 'card'], ['20', '12']),
    'negative' => $split(['cash', 'card'], ['-1', '24']),
    'one part' => $split(['cash'], ['23']),
    'unknown method' => $split(['cash', 'iou'], ['10', '13']),
    'no rows' => ['fiscal_payment_type' => 'split'],
] as $name => $o) {
    check("a split that is $name is refused", vms_invoice($inv, [['Widget', 2, 10, 15]], $o)['status'] === 'failed');
}
check('nothing was posted or signed by those', $count('invoice_list') === $n && $count('journal_entries') === $j && $fake->signCount === $signs);

$made = vms_invoice($inv, [['Widget', 2, 10, 15]], $split(['cash', 'card'], ['10.00', '13.00']) + ['product_id' => [(string)$pid]]);
$id = (int)($made['id'] ?? 0);
check('the split is signed with both methods', $pays() === [[1, 10.0], [2, 13.0]] && $sum() === vms_sum($fake->lastBody()));
$fs = new FiscalisationService($c);
$fs->copy(1, 'invoice', $id);
check('a copy carries the same payments and gtin', $pays() === [[1, 10.0], [2, 13.0]] && $fake->lastBody()['invoiceType'] === 2 && $fake->lastBody()['items'][0]['gtin'] === '09400000000016');

$made = vms_invoice($inv, [['Widget', 2, 10, 15]], $split(['cash', 'card', 'cash'], ['5', '13', '5']));
$id = (int)$made['id'];
check('parts of one method are sent as one entry', $pays() === [[1, 10.0], [2, 13.0]]);
$inv->cancel($id);
check('cancelling refunds the same methods', $fake->lastBody()['transactionType'] === 1 && $pays() === [[1, 10.0], [2, 13.0]]);

/* A split of one method twice is signed as one entry, and its refund keeps that method. */
$made = vms_invoice($inv, [['Widget', 2, 10, 15]], $split(['card', 'card'], ['10', '13']));
check('two parts of one method are sent as one', $pays() === [[2, 23.0]]);
$cn->issue(['note_type' => 'credit', 'document_id' => (string)$made['id'], 'note_date' => '2026-03-28', 'reason' => 'return',
    'line_desc' => ['Returned'], 'line_qty' => ['1'], 'line_price' => ['10'], 'line_tax' => ['15'], 'line_product' => ['0'], 'line_return' => ['0']]);
check('its credit note is refunded to the same method', $fake->lastBody()['transactionType'] === 1 && $pays() === [[2, 11.5]]);

/* Cash sale paid by several methods */
$c->query("INSERT INTO account_list (tenant_id, code, name, type, status) VALUES (1, 'B9', 'Card clearing', 'Bank', 1)");
$bank = (int)$c->insert_id;
$cash = new CashSaleService($c, $s);
$sale = function (array $o = []) {
    $t = \App\Services\InvoiceService::computeTotals([['qty' => 2, 'price' => 10, 'discount_pct' => 0, 'tax_rate' => 15]], 'exclusive', 0);
    return $o + ['cash_token' => bin2hex(random_bytes(16)), 'party_id' => 'walkin', 'invoice_date' => '2026-03-10', 'tax_type' => 'exclusive', 'discount' => '0',
        'item_name' => ['Widget'], 'item_desc' => [''], 'item_qty' => [2], 'item_price' => [10], 'item_discount_pct' => [0], 'item_tax_rate' => [15],
        'subtotal' => $t['subtotal'], 'tax_amount' => $t['tax'], 'total' => $t['total']];
};
$run = fn (array $p) => json_decode($cash->sell($p), true);
$two = fn (string $x, string $y) => ['cash_methods' => ['cash', 'card'], 'cash_accounts' => ['', (string)$bank], 'cash_amounts' => [$x, $y]];
$n = $count('invoice_list');
$p = $count('payment_list');
check('parts that do not add up post nothing', $run($sale($two('10', '10')))['status'] === 'failed' && $count('invoice_list') === $n);
check('another account id is refused', $run($sale(['cash_accounts' => ['', '999999']] + $two('10', '13')))['status'] === 'failed' && $count('invoice_list') === $n);
$first = $sale($two('10', '13'));
$r = $run($first);
$id = (int)($r['invoice_id'] ?? 0);
$inv1 = $row("SELECT * FROM invoice_list WHERE id = $id");
check('the split cash sale is paid in full', ($r['status'] ?? '') === 'success' && $inv1['status'] === 'paid' && (float)$inv1['balance'] == 0.0);
check('signed with both methods', $pays() === [[1, 10.0], [2, 13.0]]);
$got = $c->query("SELECT p.method, p.amount, p.bank_account_id, p.journal_id FROM payment_list p JOIN payment_allocations a ON a.payment_id = p.id WHERE a.invoice_id = $id ORDER BY p.id")->fetch_all(MYSQLI_ASSOC);
check('one receipt for each method, in the chosen account', count($got) === 2 && $got[0]['method'] === 'cash' && (float)$got[0]['amount'] == 10.0
    && $got[1]['method'] === 'card' && (int)$got[1]['bank_account_id'] === $bank);
$dr = $c->query("SELECT COUNT(*) FROM journal_items WHERE journal_id = {$got[1]['journal_id']} AND account_id = $bank")->fetch_row()[0];
check('the ledger has the card part in its own account', (int)$dr === 1);
$again = $run($first);
check('sending it again records nothing more', $again['status'] === 'success' && $count('payment_list') === $p + 2 && $count('invoice_list') === $n + 1);

$c->query("CREATE TRIGGER no_card BEFORE INSERT ON payment_list FOR EACH ROW BEGIN IF NEW.method = 'card' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF; END");
$half = $sale($two('10', '13'));
$r = $run($half);
check('a part that fails is reported with what was recorded', $r['status'] === 'partial' && str_contains($r['msg'], 'only 10.00 of 23.00'));
check('and trying again repeats that answer', $run($half)['status'] === 'partial' && $count('payment_list') === $p + 3);
$c->query('DROP TRIGGER no_card');

/* VMS off */
[$c, $fake] = vms_world(false);
$cash = new CashSaleService($c, $s);
$run = fn (array $p) => json_decode($cash->sell($p), true);
$r = $run($sale(['cash_methods' => ['cash', 'card'], 'cash_accounts' => ['', ''], 'cash_amounts' => ['3', '20']]));
check('without VMS a split sale works and nothing goes to FRCS', ($r['status'] ?? '') === 'success' && $fake->calls === [] && (int)$c->query('SELECT COUNT(*) FROM payment_list')->fetch_row()[0] === 2);

nv_done();
