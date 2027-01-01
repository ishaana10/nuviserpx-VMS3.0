<?php
/** The retry queue: backoff, documents that need fixing, FRCS being down, list states, printing and the certificate rule. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService as F;
use App\Services\VmsSettingsService as S;
use App\Support\FiscalReceipt;

[$c, $fake, $inv, $cn] = vms_world();
$f = new F($c, 1, 'T');
$f->refreshTaxRates(1);   // as "Test connection" does at setup; a company with no FRCS rates cannot sell
$doc = fn (int $id, string $type = 'invoice') => vms_docs($c, $type, $id)[0] ?? [];
$minutes = fn (int $id) => (int)$c->query("SELECT CEIL(TIMESTAMPDIFF(SECOND, NOW(), next_retry_at) / 60) FROM fiscal_documents WHERE source_type = 'invoice' AND source_id = $id")->fetch_row()[0];
$list = fn () => $c->query('SELECT * FROM invoice_list WHERE tenant_id = 1')->fetch_all(MYSQLI_ASSOC);
$filtered = fn (string $state) => array_map('intval', array_column($c->query('SELECT i.id FROM invoice_list i WHERE i.tenant_id = 1' . F::stateFilterSql($state) . ' ORDER BY i.id')->fetch_all(MYSQLI_ASSOC), 'id'));

$fake->mode = 'down';
$a = (int)vms_invoice($inv, [['a', 1, 10, 15]])['id'];
check('an unreachable FRCS queues the document', $doc($a)['status'] === 'failed' && (int)$doc($a)['needs_action'] === 0 && $minutes($a) === 1);
$posts = count($fake->posts());
$f->retryPending(1);
check('it is not tried again before it is due', count($fake->posts()) === $posts);
foreach ([5, 15, 30, 60, 60] as $wait) {
    $c->query('UPDATE fiscal_documents SET next_retry_at = NOW()');
    $f->retryPending(1);
    check("the next try is $wait minutes later", $minutes($a) === $wait);
}
check('it shows as queued', $f->invoiceStates(1, $list())[$a] === 'queued' && $filtered('queued') === [$a] && $filtered('action') === [] && $filtered('signed') === []);

$fake->mode = 'http500';
$b = (int)vms_invoice($inv, [['b', 1, 10, 15]])['id'];
check('an error at FRCS is queued, not put on the user', (int)$doc($b)['needs_action'] === 0 && $minutes($b) === 1);

$fake->mode = 'reject';
$r = (int)vms_invoice($inv, [['r', 1, 10, 15]])['id'];
check('a refusal needs attention and is retried rarely', (int)$doc($r)['needs_action'] === 1 && $minutes($r) === 360);
check('it shows as needing attention', $f->invoiceStates(1, $list())[$r] === 'action' && $filtered('action') === [$r]);

$fake->mode = 'down';
$more = [];
for ($i = 0; $i < 4; $i++) {
    $more[] = (int)vms_invoice($inv, [['m', 1, 10, 15]])['id'];
}
$f->makeDue(1);
$calls = count($fake->calls);
$res = $f->retryPending(1);
check('a run stops after three unanswered tries', $res['left'] === 3 && $res['signed'] === 0 && count($fake->calls) - $calls <= 6);

$fake->mode = 'ok';
$f->makeDue(1);
$f->retryPending(1);
check('everything is signed once FRCS is back', $filtered('queued') === [] && $filtered('action') === [] && $doc($a)['status'] === 'signed' && $doc($a)['next_retry_at'] === null);
check('it shows as signed', $f->invoiceStates(1, $list())[$a] === 'signed' && in_array($a, $filtered('signed'), true));

// A credit note waiting for its sale goes as soon as the sale is signed.
$fake->mode = 'down';
$x = (int)vms_invoice($inv, [['x', 2, 10, 15]])['id'];
$n = (int)json_decode($cn->issue(['note_type' => 'credit', 'document_id' => $x, 'note_date' => '2026-03-11', 'reason' => 'Return',
    'line_desc' => ['x'], 'line_qty' => [1], 'line_price' => [10], 'line_tax' => [15], 'line_product' => [0], 'line_return' => ['']]), true)['id'];
check('the credit note waits for the sale', (int)$doc($n, 'credit_note')['needs_action'] === 0 && $f->invoiceStates(1, $list())[$x] === 'queued');
$fake->mode = 'ok';
$f->retry(1, (int)$doc($x)['id']);
check('signing the sale makes the credit note due', $doc($n, 'credit_note')['next_retry_at'] === null && (int)$doc($n, 'credit_note')['needs_action'] === 0);
$f->retryPending(1);
check('the credit note is then signed and the invoice shows part refunded', $doc($n, 'credit_note')['status'] === 'signed' && $f->invoiceStates(1, $list())[$x] === 'part');
check('the printed set holds the sale and the refund', array_column($f->signedForInvoice(1, $x), 'transaction_type') === ['sale', 'refund']);
check('and none of it for another company', $f->signedForInvoice(2, $x) === []);

// A cancelled invoice that FRCS never signed leaves the queue.
$fake->mode = 'reject';
$y = (int)vms_invoice($inv, [['y', 1, 10, 15]])['id'];
$inv->cancel($y);
check('a cancelled unsigned invoice is set aside', $doc($y)['status'] === 'void' && $f->invoiceStates(1, $list())[$y] === '' && !in_array($y, $filtered('action'), true));

// Part refunds, a waiting credit note, and a suspended company.
$fake->mode = 'ok';
$p = (int)vms_invoice($inv, [['p', 2, 10, 15]])['id'];
$cn->issue(['note_type' => 'credit', 'document_id' => $p, 'note_date' => '2026-03-11', 'reason' => 'One back',
    'line_desc' => ['p'], 'line_qty' => [1], 'line_price' => [10], 'line_tax' => [15], 'line_product' => [0], 'line_return' => ['']]);
check('a part refund is not shown as refunded', $f->invoiceStates(1, $list())[$p] === 'part' && in_array($p, $filtered('signed'), true));
$fake->mode = 'down';
$w = (int)vms_invoice($inv, [['w', 1, 10, 15]])['id'];
$cn->issue(['note_type' => 'credit', 'document_id' => $w, 'note_date' => '2026-03-11', 'reason' => 'Return',
    'line_desc' => ['w'], 'line_qty' => [1], 'line_price' => [10], 'line_tax' => [15], 'line_product' => [0], 'line_return' => ['']]);
check('a credit note behind a queued sale is queued too', $f->invoiceStates(1, $list())[$w] === 'queued');
$fake->mode = 'ok';
$c->query('UPDATE tenants SET status = 0 WHERE id = 1');
$posts = count($fake->posts());
$z = (int)vms_invoice($inv, [['z', 1, 10, 15]])['id'];
check('a suspended company sends nothing and its invoice is held', count($fake->posts()) === $posts && $f->outputProblem(1, 'invoice', $z) !== null);
$c->query('UPDATE tenants SET status = 1 WHERE id = 1');

// Receipt wording.
$row = ['invoice_type' => 'copy', 'transaction_type' => 'refund', 'response_json' => json_encode(['journal' => "COPY REFUND\nTotal Refund: 1.00\n=== END ===", 'messages' => 'Success'])];
$text = implode("\n", array_column(FiscalReceipt::parts($row)['lines'], 0));
check('a refund copy has a line for the buyer to sign', str_contains($text, 'Buyer signature'));
check("FRCS's \"Success\" is not printed", FiscalReceipt::parts($row)['messages'] === '');

// Production: one certificate, one company.
$c->query("UPDATE vms_settings SET environment = 'production' WHERE tenant_id = 1");
$print = $c->query('SELECT cert_fingerprint FROM vms_settings WHERE tenant_id = 1')->fetch_row()[0];
check('the certificate fingerprint is kept', strlen($print) === 64);
$pfx = vms_pfx();
$prod = ['environment' => 'production', 'vsdc_url' => 'https://vsdc.vms.frcs.org.fj', 'pfx_password' => 'secret', 'pac' => 'AB12CD'];
$s = new S($c);
check('a company can upload its own certificate', $s->save(1, $prod, $pfx) === null);
check('another company cannot use the same one in production', str_contains((string)$s->save(2, $prod, $pfx), 'already used'));
check('the sandbox allows a shared test certificate', $s->save(2, ['environment' => 'sandbox', 'pfx_password' => 'secret', 'pac' => 'AB12CD'], $pfx) === null);
