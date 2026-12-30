<?php
/** Fiscal pro forma receipts of one quote / order, on its page. Expects $conn, $_settings, $order. */
if (!isset($order) || !\App\Support\Features::vms()) {
    return;
}
$fsvc = new \App\Services\FiscalisationService($conn);
$ftenant = (int)$_settings->active_tenant_id();
$fdocs = array_values(array_filter($fsvc->documents($ftenant, 'sales_order', (int)$order['id']), static fn ($d) => $d['status'] !== 'void'));
$fon = $fsvc->enabled($ftenant);
if (!$fdocs && !$fon) {
    return;
}
$fcan = $fon && $_settings->can_access('sales_orders_edit');
[$fsale, $frefund] = $fsvc->proforma($ftenant, (int)$order['id']);
$fissue = $fcan && (!$fsale || $fsale['status'] !== 'signed' || ($frefund && $frefund['status'] === 'signed')) && !$fsvc->proformaProblem($order);
$fback = $fcan && $fsale && $fsale['status'] === 'signed' && (!$frefund || $frefund['status'] !== 'signed');
?>
<div class="px-4 pb-3 no-print">
    <h6 class="font-weight-bold">Fiscal pro forma (FRCS)</h6>
    <?php foreach ($fdocs as $d): ?>
        <div class="mb-1">
            Pro forma <?= htmlspecialchars($d['transaction_type']) ?>:
            <?php if ($d['status'] === 'signed'): ?>
                <b><?= htmlspecialchars((string)$d['sdc_invoice_number']) ?></b>
                <a class="btn btn-xs btn-outline-secondary ml-1" target="_blank" rel="noopener" href="invoices/fiscal_receipt.php?id=<?= (int)$d['id'] ?>">View / print receipt</a>
            <?php else: ?>
                <span class="text-warning">not signed yet: <?= htmlspecialchars((string)$d['error_message']) ?></span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($fissue): ?><button type="button" class="btn btn-sm btn-primary nv-proforma" data-f="issue_fiscal_proforma">Issue fiscal pro forma</button><?php endif; ?>
    <?php if ($fback): ?><button type="button" class="btn btn-sm btn-outline-danger nv-proforma" data-f="refund_fiscal_proforma">Refund fiscal pro forma</button><?php endif; ?>
</div>
<script>
$(function () {
    $('.nv-proforma').on('click', function () {
        var b = $(this);
        b.prop('disabled', true);
        start_loader();
        $.ajax({ url: _base_url_ + 'classes/Master.php?f=' + b.data('f'), method: 'POST', data: {id: <?= (int)$order['id'] ?>}, dataType: 'json',
            error: function () { alert_toast('An error occurred.', 'error'); end_loader(); b.prop('disabled', false); },
            success: function (r) {
                if (r && r.status === 'success') { location.reload(); }
                else { alert_toast($('<div>').text((r && r.msg) || 'An error occurred.').html(), 'error'); end_loader(); b.prop('disabled', false); }
            } });
    });
});
</script>
