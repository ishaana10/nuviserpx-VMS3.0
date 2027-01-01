<?php
/** Money received in advance on one quote / order, on its page. Expects $conn, $_settings, $order. */
if (!isset($order) || in_array($order['type'], ['po', 'purchase_order'], true)) {
    return;
}
$atenant = (int)$_settings->active_tenant_id();
$advances = \App\Services\AdvanceService::ofOrder($conn, $atenant, (int)$order['id']);
$aleft = round((float)$order['total'] - \App\Services\AdvanceService::held($conn, $atenant, (int)$order['id']), 2);
$acan = $_settings->can_access('sales_orders_edit');
$aopen = $acan && $aleft > 0 && empty($order['delivery_mode']) && in_array($order['status'], ['proforma', 'draft', 'confirmed'], true);
if (!$advances && !$aopen) {
    return;
}
$afs = \App\Support\Features::vms() ? new \App\Services\FiscalisationService($conn) : null;
$abanks = $conn->query("SELECT id, name FROM account_list WHERE tenant_id = {$atenant} AND delete_flag = 0 AND type = 'Bank' ORDER BY name");
?>
<div class="px-4 pb-3 no-print">
    <h6 class="font-weight-bold">Advances received</h6>
    <?php if ($advances): ?>
    <table class="table table-sm table-bordered w-auto">
        <thead><tr><th>Receipt</th><th>Date</th><th class="text-right">Amount</th><th>Status</th><th>FRCS</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($advances as $a): ?>
            <tr>
                <td><?= htmlspecialchars((string)$a['payment_no']) ?></td>
                <td><?= date('d M Y', strtotime($a['payment_date'])) ?></td>
                <td class="text-right"><?= number_format((float)$a['amount'], 2) ?></td>
                <td><?= $a['status'] === 'cancelled' ? ((int)$a['by_mistake'] ? 'Cancelled' : 'Refunded') : ($a['invoice_id'] ? 'Used on invoice' : 'Held') ?></td>
                <td>
                    <?php foreach ($afs ? $afs->documents($atenant, 'advance', (int)$a['payment_id']) : [] as $d): ?>
                        <?php if ($d['status'] === 'void' || $d['invoice_type'] !== 'advance') { continue; } ?>
                        <div>
                            <?= $d['transaction_type'] === 'refund' ? 'Refund' : 'Sale' ?>:
                            <?php if ($d['status'] === 'signed'): ?>
                                <a target="_blank" rel="noopener" href="invoices/fiscal_receipt.php?id=<?= (int)$d['id'] ?>"><?= htmlspecialchars((string)$d['sdc_invoice_number']) ?></a>
                            <?php else: ?>
                                <span class="text-warning">not signed yet: <?= htmlspecialchars((string)$d['error_message']) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td>
                <td>
                    <?php if ($acan && $a['status'] !== 'cancelled' && !$a['invoice_id']): ?>
                        <button type="button" class="btn btn-xs btn-outline-danger nv-advance-back" data-id="<?= (int)$a['payment_id'] ?>" data-mistake="0">Refund</button>
                        <button type="button" class="btn btn-xs btn-outline-secondary nv-advance-back" data-id="<?= (int)$a['payment_id'] ?>" data-mistake="1">Entered in error</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
    <?php if ($aopen): ?>
    <form id="nv-advance" class="form-inline">
        <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">
        <input type="number" name="amount" step="0.01" min="0.01" max="<?= number_format($aleft, 2, '.', '') ?>" class="form-control form-control-sm mr-2 mb-1" placeholder="Amount (up to <?= number_format($aleft, 2) ?>)" required>
        <select name="method" class="form-control form-control-sm mr-2 mb-1">
            <?php foreach (['cash' => 'Cash', 'card' => 'Card', 'check' => 'Cheque', 'wire' => 'Bank transfer', 'mobile' => 'Mobile money', 'voucher' => 'Voucher', 'other' => 'Other'] as $k => $label): ?>
                <option value="<?= $k ?>"><?= $label ?></option>
            <?php endforeach; ?>
        </select>
        <select name="bank_account_id" class="form-control form-control-sm mr-2 mb-1">
            <option value="">Default cash account</option>
            <?php while ($abanks && ($b = $abanks->fetch_assoc())): ?>
                <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
            <?php endwhile; ?>
        </select>
        <input type="date" name="advance_date" value="<?= date('Y-m-d') ?>" class="form-control form-control-sm mr-2 mb-1" required>
        <button type="submit" class="btn btn-sm btn-primary mb-1">Record advance</button>
    </form>
    <?php endif; ?>
</div>
<script>
$(function () {
    function send(action, data, button) {
        button.prop('disabled', true);
        start_loader();
        $.ajax({ url: _base_url_ + 'classes/Master.php?f=' + action, method: 'POST', data: data, dataType: 'json',
            error: function () { alert_toast('An error occurred.', 'error'); end_loader(); button.prop('disabled', false); },
            success: function (r) {
                if (r && r.status === 'success') { alert_toast($('<div>').text(r.msg).html(), 'success'); setTimeout(function () { location.reload(); }, 1500); }
                else { alert_toast($('<div>').text((r && r.msg) || 'An error occurred.').html(), 'error'); end_loader(); button.prop('disabled', false); }
            } });
    }
    $('#nv-advance').on('submit', function (e) {
        e.preventDefault();
        send('record_advance', $(this).serialize(), $(this).find('[type=submit]'));
    });
    $('.nv-advance-back').on('click', function () {
        var b = $(this), mistake = b.data('mistake');
        nvConfirm(mistake == 1 ? 'Cancel this advance as entered in error? No money changed hands.' : 'Refund this advance? The money goes back to the customer.',
            function () { send('refund_advance', {id: b.data('id'), mistake: mistake}, b); });
    });
});
</script>
