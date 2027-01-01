<?php
// Guideline 10.1: advances are signed as Advance Sale / Refund, chained by reference; the final sale shows only the balance.
require __DIR__ . '/_vms.php';
use App\Services\AdvanceService;

[$c, $f, $inv] = vms_world();
$set = new SystemSettings();
$app = \App\Core\Container::getInstance();
$app->singleton(\App\Services\InvoiceService::class, $inv);
$app->singleton(mysqli::class, $c);
$app->singleton(SystemSettings::class, $set);
$so = new \App\Services\SalesOrderService($c, $set);
$adv = new AdvanceService($c, $set);
$today = date('Y-m-d');
$j = static fn (string $s): array => (array)json_decode($s, true);
$ok = static fn (array $r): bool => ($r['status'] ?? '') === 'success';

/** lines: [name, price, rate] */
$order = function (array $lines, array $o = []) use ($c, $so, $today, $j) {
    $_POST = $o + ['party_id' => '1', 'order_date' => $today, 'type' => 'sales_order', 'status' => 'proforma', 'subtotal' => '0', 'tax_amount' => '0', 'discount' => '0', 'total' => '0',
        'item_name' => array_column($lines, 0), 'item_desc' => array_fill(0, count($lines), ''), 'item_qty' => array_fill(0, count($lines), '1'),
        'item_price' => array_column($lines, 1), 'item_tax_rate' => array_column($lines, 2), 'product_id' => array_fill(0, count($lines), '')];
    $r = $j($so->save_sales_order());
    return [$r, (int)$c->query('SELECT MAX(id) FROM sales_order_list')->fetch_row()[0]];
};
/** Debit less credit of the account with this name. */
$bal = static function (string $name) use ($c): float {
    $q = $c->query("SELECT COALESCE(SUM(IF(ji.entry_side = 'debit', ji.amount, -ji.amount)), 0) FROM journal_items ji
        JOIN account_list a ON a.id = ji.account_id JOIN journal_entries e ON e.id = ji.journal_id WHERE a.tenant_id = 1 AND a.name = '" . $c->real_escape_string($name) . "'");
    return round((float)$q->fetch_row()[0], 2);
};
$acct = static fn (string $role): string => (string)$c->query('SELECT name FROM account_list WHERE id = ' . (new \App\Services\AccountDefaultsService($c, $set))->resolve($role))->fetch_row()[0];
$pay = static fn (int $id): array => $c->query("SELECT * FROM payment_list WHERE id = $id")->fetch_assoc();
$vat = static fn (): float => (float)(new \App\Services\TaxReturnService($c, $set))->compute('2000-01-01', date('Y-m-d', strtotime('+1 day')))['totals']['output_tax'];
$rec = static fn (int $o, float $amt, array $x = []) => $j($adv->record($o, $x + ['amount' => (string)$amt, 'method' => 'cash', 'advance_date' => date('Y-m-d')]));

/* ---- two advances ---- */
[$r, $o] = $order([['Construction', 1000, 15]]);
check('order saves: ' . ($r['msg'] ?? ''), $ok($r));
$a1 = $rec($o, 345);
check('an advance is recorded: ' . ($a1['msg'] ?? ''), $ok($a1));
$b = $f->lastBody();
$d1 = vms_docs($c, 'advance', (int)($a1['id'] ?? 0))[0] ?? [];
check('signed as an Advance Sale', ($d1['status'] ?? '') === 'signed' && $b['invoiceType'] === 4 && $b['transactionType'] === 0);
check('for the amount received, under the order rate', vms_sum($b) === 345.0 && $b['items'][0]['labels'] === ['A']);
check('with the buyer TIN and payment method', ($b['buyerId'] ?? '') === '50-12345-0-1' && $b['payment'] == [['amount' => 345, 'paymentType' => 1]]);
check('the first advance refers to nothing', !isset($b['referentDocumentNumber']));
check('cash is received', $bal($acct('cash')) === 345.0);
check('held as a customer deposit, net of VAT', $bal('Customer Deposits') === -300.0);
check('not as income', $bal($acct('revenue')) === 0.0);
check('VAT on the advance is in the tax return', $vat() === 45.0);
$a2 = $rec($o, 460);
check('a further advance refers to the one before', $ok($a2) && ($f->lastBody()['referentDocumentNumber'] ?? '') === $d1['sdc_invoice_number']);
$d2 = vms_docs($c, 'advance', (int)($a2['id'] ?? 0))[0] ?? [];
$n = $f->signCount;
check('advances cannot exceed the order total', !$ok($rec($o, 400)) && $f->signCount === $n);
check('nothing is taken for nothing', !$ok($rec($o, 0)));

/* ---- what is held protects the order and the receipt ---- */
[$r] = $order([['Construction', 500, 15]], ['id' => (string)$o]);
check('the order cannot be edited below what was received', !$ok($r) && str_contains((string)($r['msg'] ?? ''), 'advance'));
$_POST = ['id' => (string)$o];
check('nor deleted', !$ok($j($so->delete_sales_order())));
$ps = new \App\Services\PaymentService($c, $set);
check('the advance receipt is not cancelled from Payments', !$ok($j($ps->deletePayment((int)$a1['id']))) && $pay((int)$a1['id'])['status'] === 'posted');

/* ---- the final sale ---- */
$confirmed = $so->confirm_sales_order_internal($o);
$iid = (int)$c->query("SELECT invoice_id FROM sales_order_list WHERE id = $o")->fetch_row()[0];
$b = $f->lastBody();
check('the order is invoiced', $confirmed && $iid > 0);
check('FRCS gets a Normal Sale for the balance only', $b['invoiceType'] === 0 && vms_sum($b) === 345.0);
check('referring to the last advance', ($b['referentDocumentNumber'] ?? '') === ($d2['sdc_invoice_number'] ?? '-'));
check('with that balance as the payment', $b['payment'] == [['amount' => 345, 'paymentType' => 0]]);
$i = $c->query("SELECT * FROM invoice_list WHERE id = $iid")->fetch_assoc();
check('the invoice shows the advances as paid', (float)$i['total'] === 1150.0 && (float)$i['paid_amount'] === 805.0 && (float)$i['balance'] === 345.0 && $i['status'] === 'partially_paid');
check('the deposit is used up', $bal('Customer Deposits') === 0.0);
check('only the balance is receivable', $bal($acct('receivable')) === 345.0);
check('the tax return counts the VAT once', $vat() === 150.0);
check('an applied advance cannot be refunded', !$ok($j($adv->refund((int)$a2['id'], false))));

/* ---- cancelling the final sale releases the advances ---- */
$x = $j($inv->cancel($iid));
check('the invoice can be cancelled: ' . ($x['msg'] ?? ''), $ok($x));
check('only the balance is refunded at FRCS', vms_sum($f->lastBody()) === 345.0 && $f->lastBody()['transactionType'] === 1);
check('the advances are held again', $bal('Customer Deposits') === -700.0 && $bal($acct('receivable')) === 0.0 && $vat() === 105.0);

/* ---- giving money back, and an entry made in error ---- */
$x = $j($adv->refund((int)$a2['id'], false));
$b = $f->lastBody();
check('an advance can be refunded: ' . ($x['msg'] ?? ''), $ok($x) && $b['invoiceType'] === 4 && $b['transactionType'] === 1 && vms_sum($b) === 460.0);
check('with the buyer, referring to that advance', ($b['buyerId'] ?? '') === '50-12345-0-1' && ($b['referentDocumentNumber'] ?? '') === $d2['sdc_invoice_number']);
$x = $j($adv->refund((int)$a1['id'], true));
$b = $f->lastBody();
check('an advance entered in error is cancelled with the seller TIN', $ok($x) && $b['invoiceType'] === 4 && $b['transactionType'] === 1 && ($b['buyerId'] ?? '') === '162586804');
check('nothing is left held', $bal('Customer Deposits') === 0.0 && $bal($acct('cash')) === 0.0 && $vat() === 0.0);
check('it cannot be refunded twice', !$ok($j($adv->refund((int)$a1['id'], false))));

/* ---- two rates ---- */
[, $o] = $order([['Taxed', 100, 15], ['Free', 50, 0]]);
$x = $rec($o, 66);
$by = array_column($f->lastBody()['items'], 'totalAmount', null);
check('an advance is split over the order rates', $ok($x) && $by == [46, 20]);
$so->confirm_sales_order_internal($o);
$sum = [];
foreach ($f->lastBody()['items'] as $it) { $sum[$it['labels'][0]] = ($sum[$it['labels'][0]] ?? 0) + $it['totalAmount']; }
check('and the balance keeps each rate right', ($sum['A'] ?? 0) == 69 && ($sum['B'] ?? 0) == 30);

/* ---- paid in full in advance ---- */
[, $o] = $order([['Paid first', 100, 15]]);
$rec($o, 115);
$done = $so->confirm_sales_order_internal($o);
check('a fully advanced sale is invoiced and signed at zero', $done && $f->lastBody()['invoiceType'] === 0 && vms_sum($f->lastBody()) === 0.0);

/* ---- FRCS away ---- */
[, $o] = $order([['Later', 200, 15]]);
$f->mode = 'down';
$x = $rec($o, 100);
check('an advance is still recorded when FRCS is away', $ok($x));
$so->confirm_sales_order_internal($o);
$iid = (int)$c->query("SELECT invoice_id FROM sales_order_list WHERE id = $o")->fetch_row()[0];
check('the final sale waits for the advance', (vms_docs($c, 'invoice', $iid)[0]['status'] ?? '') === 'failed');
$f->mode = 'ok';
$fs = new \App\Services\FiscalisationService($c);
$fs->makeDue(1);
$fs->retryPending(1);
$fs->makeDue(1);
$fs->retryPending(1);
$d = vms_docs($c, 'advance', (int)($x['id'] ?? 0))[0] ?? [];
$s = vms_docs($c, 'invoice', $iid)[0] ?? [];
check('both are signed later', ($d['status'] ?? '') === 'signed' && ($s['status'] ?? '') === 'signed');
check('in the right order', (json_decode((string)($s['request_json'] ?? ''), true)['referentDocumentNumber'] ?? '') === ($d['sdc_invoice_number'] ?? '-'));

/* ---- daily report ---- */
$rep = $fs->enabled(1) ? (new \App\Services\FiscalReportService($c))->build(1, '2026-03-10', '2026-03-10') : [];
check('advance receipts are counted as advances', ($rep['counts'][4][0] ?? 0) === 5 && ($rep['counts'][4][1] ?? 0) === 2);


/* ---- what the customer is handed ---- */
[, $o] = $order([['Receipt', 100, 15]]);
$x = $rec($o, 50);
$note = \App\Support\PaymentFiscalNote::forPayment($c, 1, (int)$x['id']);
$d = vms_docs($c, 'advance', (int)$x['id'])[0];
check('the payment receipt names the FRCS advance invoice', str_contains(implode(' ', $note['lines'] ?? []), 'advance invoice ' . $d['sdc_invoice_number']));
$p = $fs->printable(1, $d);
$q = $fs->printable(1, $d);
check('the advance receipt is issued once, then as a copy', ($p['doc']['invoice_type'] ?? '') === 'advance' && ($q['doc']['invoice_type'] ?? '') === 'copy' && $f->lastBody()['invoiceType'] === 2);
$title = [\App\Support\FiscalInvoicePdf::class, 'title'];
check('a copy of an advance receipt is still titled as an advance', $title($p['doc']) === 'ADVANCE INVOICE' && $title($q['doc']) === 'ADVANCE INVOICE'
    && $title(['transaction_type' => 'refund'] + $q['doc']) === 'ADVANCE REFUND');
