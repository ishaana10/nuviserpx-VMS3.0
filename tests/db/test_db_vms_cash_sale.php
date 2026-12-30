<?php
/** Cash sale (post, pay, sign with the right FRCS payment type, never twice) and the wording on payment receipts. */
require __DIR__ . '/_vms.php';

use App\Services\CashSaleService;
use App\Support\PaymentFiscalNote;

class NoCashSettings extends SystemSettings {
    public function can_access($p) { return $p !== 'payments_create'; }
}

[$c, $fake, $inv] = vms_world();
$s = new SystemSettings();
$cash = new CashSaleService($c, $s);
$count = fn (string $t) => (int)$c->query("SELECT COUNT(*) FROM $t")->fetch_row()[0];
$sale = function (array $o = []) {
    $rows = [['qty' => 2, 'price' => 10, 'discount_pct' => 0, 'tax_rate' => 15]];
    $t = \App\Services\InvoiceService::computeTotals($rows, 'exclusive', 0);
    return $o + ['cash_token' => bin2hex(random_bytes(16)), 'cash_method' => 'card', 'party_id' => 'walkin', 'invoice_date' => '2026-03-10', 'tax_type' => 'exclusive', 'discount' => '0',
        'item_name' => ['Widget'], 'item_desc' => [''], 'item_qty' => [2], 'item_price' => [10], 'item_discount_pct' => [0], 'item_tax_rate' => [15],
        'subtotal' => $t['subtotal'], 'tax_amount' => $t['tax'], 'total' => $t['total']];
};
$run = fn (array $p, ?CashSaleService $svc = null) => json_decode(($svc ?? $cash)->sell($p), true);
$row = fn (int $id) => $c->query("SELECT * FROM invoice_list WHERE id = $id")->fetch_assoc();

$first = $sale();
$r = $run($first);
$id = (int)($r['invoice_id'] ?? 0);
check('a cash sale succeeds and can be printed', ($r['status'] ?? '') === 'success' && $r['printable'] === true && $r['print_url'] === "invoices/cash_receipt.php?id=$id");
check('the invoice is paid in full', $row($id)['status'] === 'paid' && (float)$row($id)['balance'] == 0.0);
check('FRCS was told card when it was signed', ($fake->lastBody()['payment'][0]['paymentType'] ?? null) === 2 && $fake->signCount === 1);
$pay = $c->query('SELECT * FROM payment_list')->fetch_assoc();
check('the receipt has the method and amount', $pay['method'] === 'card' && (float)$pay['amount'] == 23.0);
$j = $c->query('SELECT COUNT(*) FROM journal_items WHERE journal_id = ' . (int)$pay['journal_id'])->fetch_row()[0];
check('the receipt is in the ledger', (int)$j === 2);
check('the walk-in customer was made', $c->query("SELECT name FROM party_list WHERE id = " . (int)$row($id)['party_id'])->fetch_row()[0] === CashSaleService::WALK_IN);

$again = $run($first);
check('sending the same form again does nothing new', $again['status'] === 'success' && (int)$again['invoice_id'] === $id && $count('invoice_list') === 1 && $count('payment_list') === 1 && $fake->signCount === 1);
$r2 = $run($sale(['cash_method' => 'bank_transfer']));
check('the walk-in customer is reused', $r2['status'] === 'success' && (int)$c->query("SELECT COUNT(*) FROM party_list WHERE name = 'Walk-in customer'")->fetch_row()[0] === 1);
check('bank transfer is FRCS wire', ($fake->lastBody()['payment'][0]['paymentType'] ?? null) === 4);

$n = $count('invoice_list');
check('without the right to record payments nothing is posted', $run($sale(), new CashSaleService($c, new NoCashSettings()))['status'] === 'failed' && $count('invoice_list') === $n);
check('a bad account is refused before posting', $run($sale(['cash_account_id' => '999999']))['status'] === 'failed' && $count('invoice_list') === $n);
check('an unknown method is refused', $run($sale(['cash_method' => 'iou']))['status'] === 'failed' && $count('invoice_list') === $n);
$bad = $sale(['total' => 1]);
check('an invoice that will not save posts nothing', $run($bad)['status'] === 'failed' && $count('invoice_list') === $n);
check('and its token can be used again', $run($sale(['cash_token' => $bad['cash_token']]))['status'] === 'success');

// A draft can be completed as a cash sale, once.
$draft = (int)vms_invoice($inv, [['d', 1, 10, 15]], ['status' => 'draft'])['id'];
$r3 = $run($sale(['id' => (string)$draft]));
check('a draft is posted and paid', $r3['status'] === 'success' && (int)$r3['invoice_id'] === $draft && $row($draft)['status'] === 'paid');
check('a posted invoice cannot be sold again', $run($sale(['id' => (string)$draft]))['status'] === 'failed');

// Over the credit limit does not matter when it is paid at once.
$c->query('UPDATE party_list SET credit_limit = 0 WHERE id = 1');
check('a customer with no credit can still pay cash', $run($sale(['party_id' => '1']))['status'] === 'success');

// The payment fails after the invoice is posted and signed.
$c->query("CREATE TRIGGER no_pay BEFORE INSERT ON payment_list FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
$n = $count('invoice_list');
$signs = $fake->signCount;
$lost = $sale();
$r4 = $run($lost);
check('a failed payment is reported as partial', $r4['status'] === 'partial' && str_contains($r4['msg'], 'NOT recorded') && str_contains($r4['msg'], 'Signed by FRCS'));
$r5 = $run($lost);
check('trying again makes and signs nothing more', $r5['status'] === 'partial' && (int)$r5['invoice_id'] === (int)$r4['invoice_id'] && $count('invoice_list') === $n + 1 && $fake->signCount === $signs + 1);
$c->query('DROP TRIGGER no_pay');

// FRCS down: paid, queued, nothing to print.
$fake->mode = 'down';
$r6 = $run($sale());
check('with FRCS down the sale is recorded but not printable', $r6['status'] === 'success' && $r6['printable'] === false && $r6['print_url'] === '' && str_contains($r6['msg'], 'queued'));
check('and it is paid', $row((int)$r6['invoice_id'])['status'] === 'paid');

// Payment receipt wording.
$noteFor = fn (int $invoiceId) => PaymentFiscalNote::forPayment($c, 1, (int)$c->query("SELECT payment_id FROM payment_allocations WHERE invoice_id = $invoiceId")->fetch_row()[0]);
$note = $noteFor($id);
check('a receipt says it is not a fiscal invoice and names it', $note['title'] === 'Payment receipt - this is not a fiscal invoice' && str_contains($note['lines'][0], 'SDC-TEST-1'));
check('a queued invoice is said to be not yet issued', str_contains($noteFor((int)$r6['invoice_id'])['lines'][0], 'not yet issued'));
check('another company gets nothing from this receipt', (PaymentFiscalNote::forPayment($c, 2, (int)$pay['id'])['lines'] ?? []) === []);
$pdf = (new \App\Services\PaymentService($c, $s))->receiptPdf((int)$pay['id']);
check('the PDF receipt is still built', $pdf !== null && str_starts_with($pdf['data'], '%PDF'));
$c->query('UPDATE vms_settings SET enabled = 0');
check('signed invoices keep the wording after VMS is switched off', ($noteFor($id)['lines'][0] ?? '') !== '');

// A company without VMS.
[$c, $fake] = vms_world(false);
$cash = new CashSaleService($c, $s);
$r = $run($sale());
check('without VMS the sale prints the normal invoice', $r['status'] === 'success' && $r['printable'] === true && $fake->calls === []);
check('and its receipt says nothing about FRCS', PaymentFiscalNote::forPayment($c, 1, (int)$r['payment_id']) === null);

nv_done();
