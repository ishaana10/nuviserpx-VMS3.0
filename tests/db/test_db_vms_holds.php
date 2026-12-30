<?php
/** Holds, go-live cut-off, environments and rounding. */
require __DIR__ . '/_vms.php';

use App\Services\FiscalisationService as F;
use App\Services\VmsSettingsService as S;

[$c, $fake, $inv, $cn] = vms_world();
$f = new F($c, 1, 'T');
$status = fn (int $id) => vms_docs($c, 'invoice', $id)[0]['status'] ?? 'none';

$r = vms_invoice($inv, array_fill(0, 40, ['x', 1, 1.03, 15]));
check('40 lines whose cents do not add to the total are still signed', $status((int)$r['id']) === 'signed');

$r = vms_invoice($inv, [['a', 1, 100, 15]], ['status' => 'draft']); $draft = (int)$r['id'];
check('a draft cannot be printed as a tax invoice', $inv->pdf($draft) === null);
$c->query("UPDATE invoice_list SET status = 'paid' WHERE id = $draft");
check('an issued invoice with no record is held', $f->outputProblem(1, 'invoice', $draft) !== null);
$c->query('UPDATE invoice_list SET date_updated = NOW() - INTERVAL 5 MINUTE');
$f->retryPending(1);
check('the retry job signs it', $status($draft) === 'signed' && $f->outputProblem(1, 'invoice', $draft) === null);

// Raised before signing was switched on.
$c->query('UPDATE vms_settings SET enabled = 0');
$old = (int)vms_invoice($inv, [['old', 1, 100, 15]])['id'];
sleep(1);
(new S($c))->save(1, ['enabled' => '1']);
vms_invoice($inv, [['old', 1, 100, 15]], ['id' => $old, 'notes' => 'typo']);
$c->query('UPDATE invoice_list SET date_updated = NOW() - INTERVAL 5 MINUTE');
$f->retryPending(1);
check('editing a pre go-live invoice does not sign it', $status($old) === 'none' && $f->outputProblem(1, 'invoice', $old) === null);
check('a settings save keeps the tax labels', $f->taxRates(1) !== []);

// Unanswered, then signing switched off: it can still be settled.
$fake->mode = 'lost';
$p = (int)vms_invoice($inv, [['a', 1, 100, 15]])['id'];
$fake->mode = 'ok';
$c->query('UPDATE vms_settings SET enabled = 0');
$posts = count($fake->posts());
$d = $f->retry(1, (int)vms_docs($c, 'invoice', $p)[0]['id']);
check('a pending record is looked up with signing off, without re-sending', $d['status'] === 'signed' && count($fake->posts()) === $posts);
check('a credit note against a signed sale with signing off is recorded', (function () use ($c, $f, $cn, $p) {
    $c->query("INSERT INTO credit_notes (tenant_id, note_type, note_no, note_date, party_id, document_id, subtotal, tax_amount, total, status, reason) VALUES (1, 'credit', 'CN-X', '2026-03-11', 1, $p, 10, 1.5, 11.5, 'issued', 'r')");
    $d = $f->signCreditNote(1, (int)$c->insert_id);
    return ($d['status'] ?? '') === 'failed';
})());
$c->query('UPDATE vms_settings SET enabled = 1');

// Sandbox and production are kept apart.
check('a sandbox address is refused for production', (new S($c))->save(1, ['enabled' => '1', 'environment' => 'production', 'vsdc_url' => S::SANDBOX_URL]) !== null);
$fake->mode = 'lost';
$sb = (int)vms_invoice($inv, [['s', 1, 100, 15]])['id'];
$fake->mode = 'ok';
(new S($c))->save(1, ['enabled' => '1', 'environment' => 'production', 'vsdc_url' => 'https://vsdc.vms.frcs.org.fj']);
$fake->signed = [];
$posts = count($fake->posts());
$f->retry(1, (int)vms_docs($c, 'invoice', $sb)[0]['id']);
check('a sandbox request is never re-sent to production', count($fake->posts()) === $posts && $status($sb) === 'pending');

nv_done();
