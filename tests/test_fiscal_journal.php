<?php
// The FRCS journal is read into parts without changing or losing a value; anything unknown is refused.
require dirname(__DIR__) . '/src/Support/FiscalReceipt.php';
require dirname(__DIR__) . '/src/Support/FiscalJournal.php';
use App\Support\FiscalJournal;

$fail = 0;
function check($n, $c) { global $fail; echo ($c ? 'PASS' : 'FAIL') . " - $n\n"; if (!$c) { $fail++; } }

// As returned by the FRCS sandbox.
$sale = <<<J
============ FISCAL INVOICE ============
               162586804                
           Nuvis Technologies           
           Nuvis Technologies           
   LOT 1 TOKOVUDI TOMUKA ROAD LAUTOKA   
                VITILEVU                
             NOT APPLICABLE             
Cashier:                     Super Admin
POS Number:              INV-202612-0017
POS Time:          31/12/2026 9:18:47 AM
--------------NORMAL SALE---------------
Items
========================================
Name    Price        Qty.          Total
TEST Barcode Item (D)                   
        11.50          3           34.50
----------------------------------------
Total Purchase:                    34.50
Cash:                              20.00
Card:                              14.50
========================================
Label        Name     Rate           Tax
D             VAT   15.00%          4.50
----------------------------------------
Total Tax:                          4.50
========================================
SDC Time:          31/12/2026 9:18:48 AM
SDC Invoice No:     45KNFVDE-B3M3WRO0-19
Invoice Counter:                 13/19NS
========================================

======== END OF FISCAL INVOICE =========
J;

$p = FiscalJournal::parse($sale);
check('a sandbox sale is read', $p !== null);
check('seller lines kept in order', ($p['header'] ?? []) === ['162586804', 'Nuvis Technologies', 'Nuvis Technologies', 'LOT 1 TOKOVUDI TOMUKA ROAD LAUTOKA', 'VITILEVU', 'NOT APPLICABLE']);
check('cashier, POS number and time', array_column($p['meta'] ?? [], 1) === ['Super Admin', 'INV-202612-0017', '31/12/2026 9:18:47 AM']);
check('item with its label, price, quantity and total', ($p['items'] ?? []) === [['name' => 'TEST Barcode Item', 'label' => 'D', 'price' => '11.50', 'qty' => '3', 'total' => '34.50']]);
check('total and both payments', ($p['totals'] ?? []) === [['Total Purchase', '34.50'], ['Cash', '20.00'], ['Card', '14.50']]);
check('tax row and total tax', ($p['taxes'][0] ?? []) === ['label' => 'D', 'name' => 'VAT', 'rate' => '15.00%', 'tax' => '4.50'] && $p['tax_total'] === '4.50');
check('SDC time, number and counter', array_column($p['sdc'] ?? [], 1) === ['31/12/2026 9:18:48 AM', '45KNFVDE-B3M3WRO0-19', '13/19NS']);
check('begin, type and end markers', $p['begin'] === 'FISCAL INVOICE' && $p['type'] === 'NORMAL SALE' && $p['end'] === 'END OF FISCAL INVOICE');
check('Windows line ends read the same', FiscalJournal::parse(str_replace("\n", "\r\n", $sale)) === $p);

$copy = str_replace(['============ FISCAL INVOICE ============', '======== END OF FISCAL INVOICE =========', 'NORMAL SALE', "Label        Name", "POS Time:          31/12/2026 9:18:47 AM\n"],
    ['===== THIS IS NOT A FISCAL RECEIPT =====', '===== THIS IS NOT A FISCAL RECEIPT =====', 'COPY SALE', "THIS IS NOT A FISCAL INVOICE\n========================================\nLabel        Name",
     "POS Time:          31/12/2026 9:19:55 AM\nBuyer TIN:                   50-12345-0-1\nRef No:             45KNFVDE-B3M3WRO0-19\nRef DT:            31/12/2026 9:18:48 AM\n"], $sale);
$c = FiscalJournal::parse($copy);
check('a copy keeps its warning, buyer TIN and reference', $c !== null && $c['warning'] && $c['type'] === 'COPY SALE' && in_array(['Buyer TIN', '50-12345-0-1'], $c['meta'], true) && in_array(['Ref No', '45KNFVDE-B3M3WRO0-19'], $c['meta'], true));

$long = str_replace('TEST Barcode Item (D)                   ', "Polythene water tank five thousand two h\nundred litres with fittings (D)", $sale);
check('a name over two lines is joined', (FiscalJournal::parse($long)['items'][0]['name'] ?? '') === 'Polythene water tank five thousand two hundred litres with fittings');

$sent = ['TEST Barcode Item'];
check('the sent name agrees', (FiscalJournal::parse($sale, $sent)['items'][0]['name'] ?? '') === 'TEST Barcode Item');
$name = 'Timber pine H3 treated dressed all round 100 50 3000';
$cut = str_replace('TEST Barcode Item (D)                   ', implode("\n", str_split($name . ' (D)', 40)), $sale);
check('a name cut at 40 columns keeps its spaces', (FiscalJournal::parse($cut, [$name])['items'][0]['name'] ?? '') === $name);
$stray = str_replace('TEST Barcode Item (D)', "Discount applied\nTEST Barcode Item (D)", $sale);
check('a stray line inside the items is refused', FiscalJournal::parse($stray, $sent) === null);
check('a document without the sent items is not laid out', FiscalJournal::of(['response_json' => json_encode(['journal' => $sale])]) === null);

foreach (['an unknown line' => str_replace("Cash:  ", "Loyalty points earned\nCash:  ", $sale),
          'an unknown line after the tax' => str_replace('SDC Time:', "Environment fee notice\nSDC Time:", $sale),
          'a missing SDC line' => preg_replace('/^Invoice Counter:.*\n/m', '', $sale),
          'a cut-off journal' => substr($sale, 0, 600), 'nothing' => ''] as $why => $j) {
    check("$why is refused, so the whole text is printed instead", FiscalJournal::parse($j) === null);
}
exit($fail ? 1 : 0);
