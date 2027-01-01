<?php
// Guideline 10.2: a cancellation carries the seller's TIN as buyer and refers to the document it cancels.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
[$c, $f, $inv, $cn] = vms_world();
$fs = new FiscalisationService($c);
$ok = fn (array $r) => ($r['status'] ?? '') === 'success';

/* ---- cancelling a sale ---- */
$a = (int)vms_invoice($inv, [['Widget', 1, 100, 15]], ['buyer_cost_center' => 'CC-1'])['id'];
$sale = vms_docs($c, 'invoice', $a)[0];
$r = json_decode($inv->cancel($a), true);
$b = $f->lastBody();
check('a cancelled sale is refunded', $ok($r) && ($b['transactionType'] ?? null) === 1 && ($b['invoiceType'] ?? null) === 0);
check('with the seller TIN as buyer', ($b['buyerId'] ?? '') === '162586804');
check('and no cost centre', !isset($b['buyerCostCenterId']));
check('referring to the sale', ($b['referentDocumentNumber'] ?? '') === $sale['sdc_invoice_number']);

/* ---- cancelling a refund ---- */
$a = (int)vms_invoice($inv, [['Gadget', 2, 50, 15]])['id'];
$n = (int)json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $a, 'note_date' => '2026-03-10', 'reason' => 'Wrong', 'line_desc' => ['Gadget'], 'line_qty' => [1], 'line_price' => [50], 'line_tax' => [15]]), true)['id'];
$refund = vms_docs($c, 'credit_note', $n)[0] ?? [];
check('the credit note is signed', ($refund['status'] ?? '') === 'signed');
$r = json_decode($cn->void($n), true);
$b = $f->lastBody();
check('a signed credit note can be cancelled', $ok($r));
check('by a normal sale with the seller TIN', ($b['transactionType'] ?? null) === 0 && ($b['invoiceType'] ?? null) === 0 && ($b['buyerId'] ?? '') === '162586804');
check('referring to the refund', ($b['referentDocumentNumber'] ?? '') === ($refund['sdc_invoice_number'] ?? '-'));
check('for the same items', ($b['items'] ?? null) == (json_decode((string)($refund['request_json'] ?? ''), true)['items'] ?? '-'));
check('the message gives the FRCS number', str_contains((string)($r['msg'] ?? ''), 'SDC-TEST-'));
$row = $c->query("SELECT * FROM invoice_list WHERE id = $a")->fetch_assoc();
check('the invoice shows as signed, not refunded', ($fs->invoiceStates(1, [$row])[$a] ?? '') === 'signed');
$calls = count($f->calls);
check('it cannot be cancelled twice', !$ok(json_decode($cn->void($n), true)) && count($f->calls) === $calls);

/* ---- FRCS away ---- */
$n = (int)json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $a, 'note_date' => '2026-03-10', 'reason' => 'Again', 'line_desc' => ['Gadget'], 'line_qty' => [1], 'line_price' => [50], 'line_tax' => [15]]), true)['id'];
$f->mode = 'down';
$r = json_decode($cn->void($n), true);
$f->mode = 'ok';
check('cancelled while FRCS is away, and said to be unsigned', $ok($r) && str_contains((string)$r['msg'], 'not yet signed'));
$c->query("UPDATE fiscal_documents SET next_retry_at = NULL");
$fs->retryPending(1);
$docs = vms_docs($c, 'credit_note', $n);
$last = end($docs);
check('the retry signs the cancellation', $last['transaction_type'] === 'sale' && $last['status'] === 'signed' && (json_decode($last['request_json'], true)['buyerId'] ?? '') === '162586804');
