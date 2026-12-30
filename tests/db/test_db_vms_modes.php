<?php
/** Fiscal pro forma and training receipts, and copy marking once an original has been handed out. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService;

[$c, $fake, $inv] = vms_world();
$fs = new FiscalisationService($c, 1, 'Ana');
$count = fn (string $sql) => (int)$c->query($sql)->fetch_row()[0];
$books = fn () => [$count('SELECT COUNT(*) FROM invoice_list'), $count('SELECT COUNT(*) FROM journal_entries'), $count('SELECT COUNT(*) FROM inventory_logs'), $count('SELECT COUNT(*) FROM payment_list')];

/* ---- pro forma ---- */
$c->query("INSERT INTO sales_order_list (id,tenant_id,order_no,party_id,order_date,type,subtotal,tax_amount,total,status) VALUES (7,1,'Q-7',1,'2026-03-10','proforma',20,3,23,'proforma')");
$c->query("INSERT INTO sales_order_items (sales_order_id,item_name,qty,unit_price,tax_rate,tax_amount,amount) VALUES (7,'Widget',2,10,15,3,23)");
$before = $books();
$p = $fs->signProforma(1, 7);
$body = $fake->lastBody();
check('pro forma sale is signed as invoiceType 1 sale', ($p['status'] ?? '') === 'signed' && $body['invoiceType'] === 1 && $body['transactionType'] === 0 && vms_sum($body) == 23.0 && $body['buyerId'] === '50-12345-0-1');
check('asking again sends nothing', (int)$fs->signProforma(1, 7)['id'] === (int)$p['id'] && $fake->signCount === 1);
check('another company cannot sign or refund it', $fs->signProforma(2, 7) === null && $fs->refundProforma(2, 7) === null && $fake->signCount === 1);
$r = $fs->refundProforma(1, 7);
$body = $fake->lastBody();
check('pro forma refund refers to the pro forma sale', ($r['status'] ?? '') === 'signed' && $body['invoiceType'] === 1 && $body['transactionType'] === 1 && $body['referentDocumentNumber'] === $p['sdc_invoice_number']);
check('refunding twice sends nothing', (int)$fs->refundProforma(1, 7)['id'] === (int)$r['id'] && $fake->signCount === 2);
$p2 = $fs->signProforma(1, 7);
check('after a refund a new pro forma can be issued', ($p2['status'] ?? '') === 'signed' && (int)$p2['id'] !== (int)$p['id']);
check('pro forma touches no books', $books() === $before);

$inv->fromOrderId = 7;
$res = vms_invoice($inv, [['Widget', 2, 10, 15]]);
$inv->fromOrderId = 0;
$body = $fake->lastBody();
check('the later normal sale carries the pro forma number and time', $body['invoiceType'] === 0 && ($body['referentDocumentNumber'] ?? '') === $p2['sdc_invoice_number'] && ($body['referentDocumentDT'] ?? '') === $p2['sdc_time']);
$sid = (int)$res['id'];
vms_invoice($inv, [['Other', 1, 10, 15]]);
check('an unrelated sale carries no reference', !isset($fake->lastBody()['referentDocumentNumber']));

/* ---- copies ---- */
$n = $fake->signCount;
$first = $inv->pdf($sid);
check('the first print is the original and signs nothing more', $first !== null && $fake->signCount === $n);
$set = $fs->printSet(1, $sid);
$body = $fake->lastBody();
check('the next print signs one copy', $set['problem'] === null && $set['docs'][0]['invoice_type'] === 'copy' && $fake->signCount === $n + 1
    && $body['invoiceType'] === 2 && $body['transactionType'] === 0 && $body['referentDocumentNumber'] !== null);
$again = $fs->printSet(1, $sid);
$inv->pdf($sid);
$inv->pdfForPortal($sid, 1, 1);
check('further prints and portal downloads reuse that copy', (int)$again['docs'][0]['id'] === (int)$set['docs'][0]['id'] && $fake->signCount === $n + 1);
check('the copy shows the warning', \App\Support\FiscalReceipt::parts($set['docs'][0])['warn'] === true);

$res = vms_invoice($inv, [['Widget', 1, 10, 15]]);
$id2 = (int)$res['id'];
check('original handed out once', $inv->pdf($id2) !== null);
$fake->mode = 'down';
$calls = count($fake->calls);
check('no copy, no print, while FRCS is down', $inv->pdf($id2) === null && $inv->pdfProblem !== '');
$inv->pdf($id2);
$inv->pdfForPortal($id2, 1, 1);
check('reloading does not flood FRCS', count($fake->calls) === $calls + 1);
$fake->mode = 'ok';
$c->query("UPDATE fiscal_documents SET next_retry_at = NULL WHERE invoice_type = 'copy'");
check('once it is due the copy is signed and prints', $inv->pdf($id2) !== null && $count("SELECT COUNT(*) FROM fiscal_documents WHERE source_type='invoice' AND source_id=$id2 AND invoice_type='copy'") === 1);

$res = vms_invoice($inv, [['Widget', 1, 10, 15]]);
$id3 = (int)$res['id'];
$inv->emailInvoice($id3);   // no SMTP here: the send fails
check('a failed email does not use up the original', $count("SELECT COUNT(*) FROM fiscal_documents WHERE source_type='invoice' AND source_id=$id3 AND issued_at IS NOT NULL") === 0);

/* ---- training ---- */
$before = $books();
$seq = $c->query('SELECT MAX(invoice_no) FROM invoice_list')->fetch_row()[0];
$token = bin2hex(random_bytes(16));
$lines = [['name' => 'Practice', 'qty' => 2, 'price' => 5.75, 'label' => 'A', 'gtin' => '9400000000001']];
$t = $fs->signTraining(1, $token, $lines, '', 'cash');
$body = $fake->lastBody();
check('training sale is signed as invoiceType 3', is_array($t) && $t['status'] === 'signed' && $body['invoiceType'] === 3 && $body['transactionType'] === 0 && vms_sum($body) == 11.5 && $body['items'][0]['gtin'] === '9400000000001');
$n = $fake->signCount;
$fs->signTraining(1, $token, $lines, '', 'cash');
check('a resent form does not sign again', $fake->signCount === $n && $count('SELECT COUNT(*) FROM training_sales') === 1);
check('a resent form with other lines is refused', is_string($fs->signTraining(1, $token, [['qty' => 3] + $lines[0]], '', 'cash')) && $fake->signCount === $n);
$tr = $fs->refundTraining(1, (int)$t['source_id']);
$body = $fake->lastBody();
check('training refund', ($tr['status'] ?? '') === 'signed' && $body['invoiceType'] === 3 && $body['transactionType'] === 1 && $body['referentDocumentNumber'] === $t['sdc_invoice_number']);
check('another company cannot refund it', $fs->refundTraining(2, (int)$t['source_id']) === null);
check('a bad label is refused', is_string($fs->signTraining(1, bin2hex(random_bytes(16)), [['name' => 'x', 'qty' => 1, 'price' => 1, 'label' => 'Z']], '', 'cash')));
check('training touches no books or numbering', $books() === $before && $c->query('SELECT MAX(invoice_no) FROM invoice_list')->fetch_row()[0] === $seq);

$fake->mode = 'down';
$t2 = $fs->signTraining(1, bin2hex(random_bytes(16)), $lines, '', 'cash');
$fake->mode = 'ok';
$c->query('UPDATE fiscal_documents SET next_retry_at = NULL');
$fs->retryPending(1);
check('a queued training sale is retried as training', $count("SELECT COUNT(*) FROM fiscal_documents WHERE source_type='training' AND status='signed'") === 3 && $fake->lastBody()['invoiceType'] === 3);

$c->query("INSERT INTO sales_order_list (id,tenant_id,order_no,party_id,order_date,type,subtotal,tax_amount,total,status) VALUES (8,1,'Q-8',1,'2026-03-10','proforma',20,3,23,'proforma')");
$c->query("INSERT INTO sales_order_items (sales_order_id,item_name,qty,unit_price,tax_rate,tax_amount,amount) VALUES (8,'Widget',2,10,15,3,23)");
$fake->mode = 'down';
$p8 = $fs->signProforma(1, 8);
$fake->mode = 'ok';
$c->query("UPDATE sales_order_list SET status = 'cancelled' WHERE id = 8");
$n = $fake->signCount;
check('an unsigned pro forma of a cancelled quote is set aside', $fs->retry(1, (int)$p8['id'])['status'] === 'void' && $fake->signCount === $n);

nv_done();
