<?php
/**
 * FRCS receipts of one invoice and of its credit notes, shown on the staff and customer invoice pages.
 * Expects $conn, $fiscalTenant, $fiscalInvoiceId, $fiscalStaff (show the retry and copy buttons).
 */
if (!isset($fiscalInvoiceId)) {
    return;
}
$fsvc = new \App\Services\FiscalisationService($conn);
$fsets = [['invoice', $fiscalInvoiceId, $fsvc->documents($fiscalTenant, 'invoice', $fiscalInvoiceId)]];
$fq = $conn->query("SELECT id FROM credit_notes WHERE tenant_id = " . (int)$fiscalTenant . " AND note_type = 'credit' AND document_id = " . (int)$fiscalInvoiceId . ' ORDER BY id');
foreach ($fq ? $fq->fetch_all(MYSQLI_ASSOC) : [] as $fn) {
    $fsets[] = ['credit_note', (int)$fn['id'], $fsvc->documents($fiscalTenant, 'credit_note', (int)$fn['id'])];
}
// Set-aside records of cancelled documents that were never signed are not shown.
$fsets = array_map(static fn ($s) => [$s[0], $s[1], array_values(array_filter($s[2], static fn ($d) => $d['status'] !== 'void'))], $fsets);
$fsets = array_filter($fsets, static fn ($s) => $s[2]);
$funsigned = !empty($fiscalStaff) && !$fsvc->documents($fiscalTenant, 'invoice', $fiscalInvoiceId)
    && $fsvc->enabled($fiscalTenant) && $fsvc->outputProblem($fiscalTenant, 'invoice', $fiscalInvoiceId) !== null;
if (!$fsets && !$funsigned) {
    return;
}
$fcan = !empty($fiscalStaff) && $_settings->can_access('invoices_edit');
$fon = $fcan && $fsvc->enabled($fiscalTenant);
?>
<?php // Signed receipts print only from the PDF; a number from another system stays on the printed page.
$fprinted = !array_filter($fsets, static fn (array $s): bool => (bool)array_filter($s[2], static fn (array $d): bool => $d['status'] === 'signed')); ?>
<div class="nv-fiscal border-top pt-3 mt-4 text-center<?= $fprinted ? '' : ' no-print' ?>">
<?php if ($funsigned && $fcan): ?>
    <button type="button" class="btn btn-sm btn-primary nv-fiscal-act no-print" data-f="retry_fiscal_document" data-id="<?= (int)$fiscalInvoiceId ?>" data-type="sign">Sign with FRCS now</button>
<?php endif; ?>
<?php foreach ($fsets as [$ftype, $fsource, $fdocs]):
    $fsigned = false; ?>
    <?php foreach ($fdocs as $fd):
        $fkind = ucfirst($fd['invoice_type']) . ' ' . $fd['transaction_type'] . ($ftype === 'credit_note' ? ($fd['transaction_type'] === 'sale' && $fd['invoice_type'] === 'normal' ? ' (cancels credit note)' : ' (credit note)') : '');
        // Customers are not shown copies made for reprints.
        if (empty($fiscalStaff) && $fd['invoice_type'] !== 'normal' && $fd['status'] !== 'external') {
            continue;
        }
        if ($fd['status'] === 'signed'):
            $fsigned = $fsigned || $fd['invoice_type'] === 'normal'; ?>
            <div class="d-block">
                <p class="small mb-1 no-print"><span class="badge badge-success">Signed by FRCS</span> <?= htmlspecialchars($fkind) ?>: <b><?= htmlspecialchars((string)$fd['sdc_invoice_number']) ?></b></p>
                <?php if (!empty($fiscalStaff)):
                    // The sale is already drawn as the invoice above; a copy needs only its number here.
                    $fparts = \App\Support\FiscalJournal::of($fd);
                    if ((int)$fd['id'] !== ($fiscalShownId ?? 0) && !($fparts !== null && $fd['invoice_type'] === 'copy')): ?>
                <?= $fparts !== null ? \App\Support\FiscalInvoiceHtml::block($fd, $fparts) : \App\Support\FiscalReceipt::html($fd) ?>
                <?php endif; ?>
                <?php else:
                    // The customer gets the receipt itself in the PDF, which marks every reprint as a copy.
                    $fp = \App\Support\FiscalReceipt::parts($fd); ?>
                <p class="small">Your FRCS receipt is in the PDF.<?php if ($fp['url'] !== ''): ?> <a href="<?= htmlspecialchars($fp['url']) ?>" target="_blank" rel="noopener noreferrer">Verify this invoice with FRCS</a><?php endif; ?></p>
                <?php endif; ?>
            </div>
        <?php elseif ($fd['status'] === 'external'): ?>
            <div class="mb-2">
                <?php if (!empty($fiscalStaff)): ?><span class="badge badge-primary">Signed elsewhere</span><?php endif; ?>
                FRCS fiscal number: <b><?= htmlspecialchars((string)$fd['sdc_invoice_number']) ?></b>
                <?php if (!empty($fd['sdc_time'])): ?><span class="text-muted small">(<?= htmlspecialchars((string)$fd['sdc_time']) ?>)</span><?php endif; ?>
                <?php if (!empty($fiscalStaff)): ?><div class="small text-muted no-print">Another system signed this sale. To refund it, use that system: the ERP does not sign a refund for it.</div><?php endif; ?>
            </div>
        <?php else: ?>
            <div class="alert alert-warning text-left no-print">
                <b><?= htmlspecialchars($fkind) ?>: <?= $fd['status'] === 'pending' ? 'waiting for FRCS to confirm' : 'not signed by FRCS' ?>.</b>
                <?php if (!empty($fiscalStaff)): ?> <?= htmlspecialchars((string)$fd['error_message']) ?><?php endif; ?>
                <?php if ($fcan && ($fon || $fd['status'] === 'pending')): ?> <button type="button" class="btn btn-sm btn-primary nv-fiscal-act" data-f="retry_fiscal_document" data-id="<?= (int)$fd['id'] ?>">Retry signing</button><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($fon && $fsigned): ?>
        <div class="no-print mb-2"><button type="button" class="btn btn-sm btn-outline-secondary nv-fiscal-act" data-f="issue_fiscal_copy" data-id="<?= (int)$fsource ?>" data-type="<?= $ftype ?>"><i class="fas fa-copy mr-1"></i> Issue fiscal copy<?= $ftype === 'credit_note' ? ' of credit note' : '' ?></button></div>
    <?php endif; ?>
<?php endforeach; ?>
</div>
<?php if ($fcan): ?>
<script>
$(function () {
    $('.nv-fiscal-act').on('click', function () {
        var b = $(this);
        start_loader();
        $.ajax({ url: _base_url_ + 'classes/Master.php?f=' + b.data('f'), method: 'POST', data: {id: b.data('id'), source_type: b.data('type')}, dataType: 'json',
            error: function () { alert_toast('An error occurred.', 'error'); end_loader(); },
            success: function (r) {
                if (r && r.status === 'success') { location.reload(); }
                else { alert_toast($('<div>').text((r && r.msg) || 'An error occurred.').html(), 'error'); end_loader(); }
            } });
    });
});
</script>
<?php endif; ?>
