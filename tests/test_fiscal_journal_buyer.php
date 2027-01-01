<?php
declare(strict_types=1);
// The FRCS journal with buyer details, as the sandbox printed it (45KNFVDE-B3M3WRO0-51), must still lay out.
require __DIR__ . '/../src/Support/FiscalReceipt.php';
require __DIR__ . '/../src/Support/FiscalJournal.php';
$journal = <<<'J'
============ FISCAL INVOICE ============
               162586804
           Nuvis Technologies
           Nuvis Technologies
   LOT 1 TOKOVUDI TOMUKA ROAD LAUTOKA
                VITILEVU
             NOT APPLICABLE
Cashier:                     Super Admin
Buyer:                         123456789
Buyers Cost Center:           CC-TEST-01
POS Number:              INV-202612-0025
POS Time:          31/12/2026 3:52:57 PM
--------------NORMAL SALE---------------
Items
========================================
Name    Price        Qty.          Total
Buyer details test item (G)
        11.25          1           11.25
----------------------------------------
Total Purchase:                    11.25
Other:                             11.25
========================================
Label        Name     Rate           Tax
G             VAT   12.50%          1.25
----------------------------------------
Total Tax:                          1.25
========================================
SDC Time:          31/12/2026 3:52:55 PM
SDC Invoice No:     45KNFVDE-B3M3WRO0-51
Invoice Counter:                 21/51NS
========================================
======== END OF FISCAL INVOICE =========
J;
$p = \App\Support\FiscalJournal::parse($journal, ['Buyer details test item']);
$meta = $p ? array_column($p['meta'], 1, 0) : [];
$ok = ($meta['Buyer'] ?? '') === '123456789' && ($meta['Buyers Cost Center'] ?? '') === 'CC-TEST-01';
echo ($ok ? 'PASS' : 'FAIL') . " - a receipt with a buyer and cost centre is laid out\n";
exit($ok ? 0 : 1);
