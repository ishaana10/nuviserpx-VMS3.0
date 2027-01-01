<?php
// FRCS signing end to end against a fake V-SDC: issue, locks, cancel refund, credit notes, FX, discounts, labels, timeouts.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
use App\Services\VmsSettingsService;
[$c, $f, $inv, $cn] = vms_world();
$fs = new FiscalisationService($c);
$ok = fn (array $r) => ($r['status'] ?? '') === 'success';

// Draft, then issue. The rates were read at setup.
$fs->refreshTaxRates(1);
$f->calls = [];
$d = vms_invoice($inv, [['Widget', 2, 100, 15]], ['status' => 'draft']);
$id = (int)$d['id'];
check('a draft is not sent to FRCS', $ok($d) && !$f->calls && !vms_docs($c, 'invoice', $id));
$r = vms_invoice($inv, [['Widget', 2, 100, 15]], ['id' => (string)$id]);
$b = $f->lastBody(); $doc = vms_docs($c, 'invoice', $id)[0] ?? [];
check('issuing the draft signs it once', $ok($r) && $f->signCount === 1 && ($doc['status'] ?? '') === 'signed' && ($doc['sdc_invoice_number'] ?? '') === 'SDC-TEST-1');
check('request is a normal sale with cashier, buyer TIN, one payment and label A', ($b['invoiceType'] ?? null) === 0 && ($b['transactionType'] ?? null) === 0 && ($b['cashier'] ?? '') === 'ID 1 A B' && ($b['buyerId'] ?? '') === '50-12345-0-1' && ($b['payment'][0]['amount'] ?? 0) == 230 && ($b['items'][0]['labels'] ?? []) === ['A']);
check('item: unit price is tax inclusive and total matches', ($b['items'][0]['unitPrice'] ?? 0) == 115 && vms_sum($b) === 230.0);
$h = $f->posts()[0][2];
check('PAC and a 32 character RequestId are sent', in_array('PAC: AB12CD', $h, true) && preg_match('/^RequestId: [0-9a-f]{32}$/m', implode("\n", $h)) === 1);
$fs->signInvoice(1, $id);
check('asking to sign again does not send again', $f->signCount === 1);

// Locks.
$r = vms_invoice($inv, [['Widget', 3, 100, 15]], ['id' => (string)$id]);
check('a signed invoice cannot be edited', !$ok($r) && str_contains($r['msg'], 'signed by FRCS') && (float)$c->query("SELECT total FROM invoice_list WHERE id=$id")->fetch_row()[0] === 230.0);
$r = json_decode($inv->deleteInvoice($id), true);
check('a signed invoice cannot be deleted', !$ok($r) && $c->query("SELECT 1 FROM invoice_list WHERE id=$id")->num_rows === 1);

// Cancel = fiscal refund.
$r = json_decode($inv->cancel($id), true);
$b = $f->lastBody(); $docs = vms_docs($c, 'invoice', $id);
check('cancelling sends a normal refund referencing the sale', $ok($r) && count($docs) === 2 && $docs[1]['status'] === 'signed' && $b['transactionType'] === 1 && $b['invoiceType'] === 0 && $b['referentDocumentNumber'] === 'SDC-TEST-1' && $b['referentDocumentDT'] === '2026-03-10T10:00:00.000+12:00' && vms_sum($b) === 230.0);
$r = json_decode($inv->deleteInvoice($id), true);
check('a cancelled, fiscalised invoice still cannot be deleted', !$ok($r));
$n = $f->signCount; $fs->refundInvoice(1, $id);
check('the refund is not sent twice', $f->signCount === $n);
$copy = $fs->copy(1, 'invoice', $id);
check('a copy is signed as type copy with a reference', ($copy['status'] ?? '') === 'signed' && $f->lastBody()['invoiceType'] === 2 && $f->lastBody()['referentDocumentNumber'] !== '');

// Discounts: the line totals must add up to the document total exactly.
foreach ([
    'untaxed document discount over three lines' => [[['a', 1, 33.33, 15], ['b', 1, 33.33, 15], ['c', 1, 33.34, 15]], ['discount' => 10, 'tax_type' => 'none']],
    'line discount and fractional quantity' => [[['a', 1.255, 19.99, 15, 7.5], ['b', 3, 0.07, 15]], []],
    'discount with a free last line' => [[['a', 1, 10, 15], ['b', 1, 10, 15], ['c', 1, 10, 15], ['free', 1, 0, 15]], ['discount' => 0.5, 'tax_type' => 'none']],
    'tax inclusive prices' => [[['a', 3, 9.99, 15], ['b', 1, 0.99, 15]], ['tax_type' => 'inclusive']],
] as $name => [$lines, $o]) {
    $r = vms_invoice($inv, $lines, $o); $i = (int)($r['id'] ?? 0); $b = $f->lastBody();
    $t = (float)($c->query("SELECT total FROM invoice_list WHERE id=$i")->fetch_row()[0] ?? -1);
    check("$name: signed and lines sum to $t", (vms_docs($c, 'invoice', $i)[0]['status'] ?? '') === 'signed' && vms_sum($b) === round($t, 2) && $b['payment'][0]['amount'] == $t);
    if ($name === 'discount with a free last line') {
        check('a free line stays at 0.00 (rounding is not moved onto it)', $b['items'][3]['totalAmount'] == 0);
    }
}

// Many small lines with a large discount: rounding must still reconcile.
$r = vms_invoice($inv, array_fill(0, 40, ['pin', 1, 1, 0]), ['discount' => 39.8]); $i = (int)($r['id'] ?? 0);
$doc = vms_docs($c, 'invoice', $i)[0] ?? [];
check('40 small lines with a large discount can be signed (' . ($doc['error_message'] ?? '') . ')', ($doc['status'] ?? '') === 'signed');

// Foreign currency: FRCS gets Fiji dollars.
$c->query("INSERT INTO exchange_rates (tenant_id,currency_code,rate_date,rate) VALUES (1,'USD','2026-03-01',2.2345)");
$r = vms_invoice($inv, [['a', 3, 10.01, 15], ['b', 1, 5.55, 15]], ['currency' => 'USD']); $i = (int)($r['id'] ?? 0); $b = $f->lastBody();
$t = (float)$c->query("SELECT total FROM invoice_list WHERE id=$i")->fetch_row()[0];
check("a USD invoice is signed in FJD ($t) and the lines sum to it", $ok($r) && $t > 70 && vms_sum($b) === round($t, 2) && $b['payment'][0]['amount'] == $t);

// Credit notes: partial, then the rest.
$r = vms_invoice($inv, [['Svc', 4, 50, 15]]); $i = (int)$r['id'];
$saleNo = vms_docs($c, 'invoice', $i)[0]['sdc_invoice_number'];
$note = fn (int $doc, string $price, string $tax = '15', string $qty = '1') => json_decode($cn->issue(['note_type' => 'credit', 'document_id' => (string)$doc, 'note_date' => '2026-03-28', 'reason' => 'Faulty',
    'line_desc' => ['Returned'], 'line_qty' => [$qty], 'line_price' => [$price], 'line_tax' => [$tax], 'line_product' => ['0'], 'line_return' => ['0']]), true);
$r = $note($i, '50'); $b = $f->lastBody(); $n1 = (int)($r['id'] ?? 0);
check('a partial credit note signs a refund of 57.50 referencing the sale', $ok($r) && (vms_docs($c, 'credit_note', $n1)[0]['status'] ?? '') === 'signed' && $b['transactionType'] === 1 && $b['referentDocumentNumber'] === $saleNo && vms_sum($b) === 57.5);
$r = $note($i, '150'); $n2 = (int)($r['id'] ?? 0);
check('a second credit note for the remainder signs 172.50', $ok($r) && vms_sum($f->lastBody()) === 172.5);
$r = json_decode($cn->void($n1), true);
$b = $f->lastBody();
check('a signed credit note is voided by a cancelling sale', $ok($r) && $c->query("SELECT status FROM credit_notes WHERE id=$n1")->fetch_row()[0] === 'void' && $b['transactionType'] === 0 && vms_sum($b) === 57.5);
check('an invoice with credit notes cannot be cancelled', !$ok(json_decode($inv->cancel($i), true)));

// Credit note against a foreign invoice, and against a pre-fiscal one.
$r = vms_invoice($inv, [['a', 1, 100, 15]], ['currency' => 'USD']); $i = (int)$r['id'];
$r = $note($i, '100'); $t = (float)$c->query("SELECT total FROM credit_notes WHERE id=" . (int)$r['id'])->fetch_row()[0];
check("full credit of a USD invoice refunds the FJD total ($t)", $ok($r) && vms_sum($f->lastBody()) === round($t, 2) && $t === 256.97);
putenv('VMS_ENABLED'); $r = vms_invoice($inv, [['old', 1, 10, 15]]); $old = (int)$r['id']; putenv('VMS_ENABLED=1');
$r = $note($old, '10');
check('a credit note on a pre-fiscal invoice uses the placeholder reference', $ok($r) && $f->lastBody()['referentDocumentNumber'] === 'XXXXXXXX-XXXXXXXX-1');

// Timeouts: FRCS signs but the answer is lost.
$f->mode = 'lost';
$r = vms_invoice($inv, [['T', 1, 10, 15]]); $i = (int)$r['id']; $doc = vms_docs($c, 'invoice', $i)[0];
$n = $f->signCount;
check('a lost answer leaves the invoice saved and pending', $ok($r) && $doc['status'] === 'pending');
check('pending blocks print and email', $fs->outputProblem(1, 'invoice', $i) !== null && $inv->pdf($i) === null && !$ok(json_decode($inv->emailInvoice($i, 'a@x.fj'), true)));
check('pending blocks edit and delete', !$ok(vms_invoice($inv, [['T', 2, 10, 15]], ['id' => (string)$i])) && !$ok(json_decode($inv->deleteInvoice($i), true)));
$f->mode = 'down';
check('cancel is refused while FRCS cannot confirm a pending invoice', !$ok(json_decode($inv->cancel($i), true)) && vms_docs($c, 'invoice', $i)[0]['status'] === 'pending');
$f->mode = 'ok'; $posts = count($f->posts());
$x = $fs->signInvoice(1, $i);
check('retry finds it by lookup and does not sign twice', $x['status'] === 'signed' && $f->signCount === $n && count($f->posts()) === $posts && $x['request_id'] === $doc['request_id']);

// Never reached FRCS: failed, and a retry signs.
$f->mode = 'down';
$r = vms_invoice($inv, [['D', 1, 10, 15]]); $i = (int)$r['id'];
check('an unreachable FRCS records failed, not pending', vms_docs($c, 'invoice', $i)[0]['status'] === 'failed');
$f->mode = 'ok'; $fs->makeDue(1); $res = $fs->retryPending(1);
check('retryPending signs it', $res['signed'] >= 1 && vms_docs($c, 'invoice', $i)[0]['status'] === 'signed');

// 5xx where FRCS has nothing: the same request goes again with the same RequestId.
$f->mode = 'http500';
$r = vms_invoice($inv, [['E', 1, 10, 15]]); $i = (int)$r['id']; $doc = vms_docs($c, 'invoice', $i)[0];
$sent = $f->lastBody(); $f->mode = 'ok'; $x = $fs->retry(1, (int)$doc['id']);
$rids = array_map(fn ($p) => implode(preg_grep('/^RequestId/', $p[2])), array_slice($f->posts(), -2));
check('after a 500 and an empty lookup the identical request is re-sent', $doc['status'] === 'pending' && $x['status'] === 'signed' && $f->lastBody() === $sent && $rids[0] === $rids[1]);

// Refusals and certificate trouble.
$f->mode = 'reject';
$r = vms_invoice($inv, [['R', 1, 10, 15]]); $i = (int)$r['id']; $doc = vms_docs($c, 'invoice', $i)[0];
check('a 400 is failed with the FRCS code shown', $doc['status'] === 'failed' && str_contains($doc['error_message'], '2310') && str_contains($r['msg'], '2310'));
$f->mode = 'cert';
$r = vms_invoice($inv, [['C', 1, 10, 15]]); $i = (int)$r['id'];
check('a certificate error records failed with a reason', vms_docs($c, 'invoice', $i)[0]['status'] === 'failed' && str_contains($r['msg'], 'certificate'));
$f->mode = 'ok';
check('a failed document still blocks printing', $inv->pdf($i) === null);
json_decode($inv->cancel($i), true);
$before = $f->signCount; $fs->retryPending(1);
$left = vms_docs($c, 'invoice', $i)[0];
check('cancelling an unsigned invoice leaves nothing to retry (left: ' . $left['status'] . ' ' . $left['error_message'] . ')', $c->query("SELECT COUNT(*) FROM fiscal_documents WHERE source_id=$i AND source_type='invoice' AND status IN ('failed','pending')")->fetch_row()[0] == 0);

// Secrets at rest.
$row = (new VmsSettingsService($c))->get(1);
check('PFX, password and PAC are encrypted', str_starts_with($row['pfx_enc'], 'enc:v1:') && str_starts_with($row['pfx_password_enc'], 'enc:v1:') && str_starts_with($row['pac_enc'], 'enc:v1:'));
nv_done();
