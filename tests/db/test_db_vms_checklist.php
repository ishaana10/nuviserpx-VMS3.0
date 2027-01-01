<?php
/** POS checklist: GTIN on the printed invoice, searching fiscal documents, a product's tax label, signing locked on in production. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalReportService;
use App\Services\ImportService;
use App\Services\InventoryService;
use App\Services\VmsSettingsService;
use App\Support\FiscalInvoiceHtml;
use App\Support\FiscalJournal;
use App\Support\FiscalReceipt;
use App\Support\ProductTax;

[$c, $fake, $inv] = vms_world();
$s = new SystemSettings();
$row = fn (string $sql) => $c->query($sql)->fetch_assoc();

/* ---- GTIN printed with the item ---- */
$journal = implode("\n", ['============ FISCAL INVOICE ============', '162586804', 'Test Co', 'Cashier: A', '------------- NORMAL SALE -------------', 'Items',
    '========================================', 'Name  Price  Qty.  Total', 'Widget (A)', '  10.00  1  10.00', 'Loose (A)', '  5.00  1  5.00', '----------------------------------------',
    'Total Purchase: 15.00', 'Cash: 15.00', '========================================', 'Label  Name  Rate  Tax', 'A  VAT  15.00%  1.96', 'Total Tax: 1.96',
    '========================================', 'SDC Time: 10/03/2026', 'SDC Invoice No: X-Y-1', 'Invoice Counter: 1/1NS', '======== END OF FISCAL INVOICE ========']);
$doc = ['response_json' => json_encode(['journal' => $journal]), 'status' => 'signed', 'invoice_type' => 'normal', 'transaction_type' => 'sale', 'sdc_invoice_number' => 'X-Y-1',
    'request_json' => json_encode(['items' => [['name' => 'Widget', 'gtin' => '09400000000016'], ['name' => 'Loose']]])];
$parts = FiscalJournal::of($doc);
check('the invoice layout carries the GTIN of the item that has one', ($parts['items'][0]['gtin'] ?? '') === '09400000000016' && ($parts['items'][1]['gtin'] ?? 'x') === '');
$html = FiscalInvoiceHtml::block($doc, $parts);
check('the on-screen invoice prints it once', substr_count($html, 'GTIN: 09400000000016') === 1 && substr_count($html, 'GTIN:') === 1);
$till = FiscalReceipt::html($doc);
check('the till receipt lists it after the fiscal invoice ends', str_contains($till, '09400000000016') && strpos($till, '09400000000016') > strpos($till, 'END OF FISCAL INVOICE'));

/* ---- search ---- */
$docs = [['number' => 'AAAA-BBBB-12', 'document' => 'INV-202701-0001', 'reference' => ''], ['number' => 'AAAA-BBBB-13', 'document' => 'REC-202701-0002', 'reference' => 'AAAA-BBBB-12']];
$find = fn (string $q) => array_column(FiscalReportService::matching($docs, $q), 'document');
check('a document is found by its number, SDC number or reference', $find('inv-202701') === ['INV-202701-0001'] && $find('BBBB-13') === ['REC-202701-0002']
    && $find('BBBB-12') === ['INV-202701-0001', 'REC-202701-0002'] && $find('  ') === ['INV-202701-0001', 'REC-202701-0002'] && $find('zzz') === []);

/* ---- a product's tax label ---- */
$items = new InventoryService($c, $s);
$save = fn (array $p) => json_decode($items->saveProduct($p), true);
$ok = $save(['product_code' => 'W1', 'name' => 'Widget', 'selling_price' => '10', 'tax_label' => 'B', 'is_tracked' => '0']);
$pid = (int)$row("SELECT id FROM product_list WHERE product_code = 'W1'")['id'];
check('a product saves with a tax label', ($ok['status'] ?? '') === 'success' && $row("SELECT tax_label FROM product_list WHERE id = $pid")['tax_label'] === 'B');
$save(['id' => (string)$pid, 'product_code' => 'W1', 'name' => 'Widget', 'selling_price' => '11']);
check('a save without the field keeps the label', $row("SELECT tax_label FROM product_list WHERE id = $pid")['tax_label'] === 'B');
check('a label that is too long is refused', $save(['product_code' => 'W2', 'name' => 'Other', 'tax_label' => str_repeat('A', 11)])['status'] === 'failed');
$rates = ['A' => ['rate' => 15, 'name' => 'VAT'], 'B' => ['rate' => 0, 'name' => 'Zero']];
check('a line picks up the label and its FRCS rate', ProductTax::attrs($rates, ['tax_label' => 'B']) === ' data-tax-label="B" data-tax-rate="0"'
    && ProductTax::attrs($rates, ['tax_label' => 'Z']) === '' && ProductTax::attrs($rates, ['tax_label' => null]) === '' && ProductTax::attrs([], ['tax_label' => 'B']) === '');
(new ImportService($c, $s))->run('products', "code,name,tax label\nC1,Cable,A\n", 'skip', false);
check('the label is imported', ($row("SELECT tax_label FROM product_list WHERE product_code = 'C1'")['tax_label'] ?? '') === 'A');
$save(['id' => (string)$pid, 'product_code' => 'W1', 'name' => 'Widget', 'tax_label' => '']);
check('a blank choice clears the label', $row("SELECT tax_label FROM product_list WHERE id = $pid")['tax_label'] === null);

/* ---- signing cannot be switched off once in production ---- */
$vs = new VmsSettingsService($c);
check('in the sandbox signing can be switched off and on', $vs->save(1, []) === null && (int)$vs->get(1)['enabled'] === 0 && $vs->save(1, ['enabled' => '1']) === null);
$prod = ['environment' => 'production', 'vsdc_url' => 'https://vsdc.vms.frcs.org.fj'];
check('saving for production switches signing on', $vs->save(1, $prod) === null && (int)$vs->get(1)['enabled'] === 1);
check('before any production sale the company can go back to the sandbox', $vs->save(1, ['environment' => 'sandbox', 'vsdc_url' => VmsSettingsService::SANDBOX_URL]) === null);
$vs->save(1, $prod);
vms_invoice($inv, [['Widget', 1, 10, 15]]);
$c->query("UPDATE fiscal_documents SET environment = 'production'");
$back = $vs->save(1, ['environment' => 'sandbox', 'vsdc_url' => VmsSettingsService::SANDBOX_URL]);
check('after a production sale it cannot', is_string($back) && $vs->get(1)['environment'] === 'production' && (int)$vs->get(1)['enabled'] === 1);
