<?php
/**
 * Training mode: practice sales and refunds that FRCS signs as TRAINING. Nothing here reaches invoices, stock,
 * the ledger, invoice numbering or reports.
 */
$tenant_id = (int)$_settings->active_tenant_id();
$fsvc = new \App\Services\FiscalisationService($conn);
$h = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$on = $fsvc->enabled($tenant_id);
$can = $_settings->can_access('invoices_create');
if ($on && !$fsvc->taxRates($tenant_id)) {
    $fsvc->refreshTaxRates($tenant_id);
}
$rates = $fsvc->taxRates($tenant_id);
// New lines start on the label for the company's default tax rate, not on whichever label FRCS lists first.
$defaultLabel = $rates ? $fsvc->labelForRate($tenant_id, (new \App\Services\TaxService($conn, $_settings))->defaultRate('sale')) : '';
$defaultLabel = is_string($defaultLabel) ? $defaultLabel : '';
$rates = $fsvc->taxRates($tenant_id);
$products = [];
$pq = $conn->query("SELECT name, selling_price, barcode, tax_label FROM product_list WHERE tenant_id = {$tenant_id} AND delete_flag = 0 AND status = 1 ORDER BY name LIMIT 1000");
foreach ($pq ? $pq->fetch_all(MYSQLI_ASSOC) : [] as $p) {
    $products[] = $p;
}
$sales = [];
$sq = $conn->query("SELECT * FROM training_sales WHERE tenant_id = {$tenant_id} ORDER BY id DESC LIMIT 50");
foreach ($sq ? $sq->fetch_all(MYSQLI_ASSOC) : [] as $s) {
    $docs = [];
    foreach ($fsvc->documents($tenant_id, 'training', (int)$s['id']) as $d) {
        $docs[$d['transaction_type']] = $d;
    }
    $sales[] = [$s, $docs];
}
?>
<div class="alert alert-danger text-center mb-3" style="font-size:1.6rem;font-weight:700">
    TRAINING MODE &mdash; THIS IS NOT A FISCAL INVOICE
    <div style="font-size:.95rem;font-weight:400">Practice sales only. Do not take money. Nothing here changes invoices, stock, the accounts or reports.</div>
</div>
<?php if (!$on): ?>
<div class="alert alert-warning">Fiscal signing is switched off for this company (Settings &gt; FRCS VMS).</div>
<?php elseif ($can): ?>
<div class="card card-outline card-danger">
    <div class="card-header"><h3 class="card-title">New training sale</h3></div>
    <div class="card-body">
        <?php if (!$rates): ?><div class="alert alert-warning">The FRCS tax labels could not be read. Check the connection under Settings &gt; FRCS VMS and reload this page.</div><?php endif; ?>
        <form id="training-form" autocomplete="off">
            <input type="hidden" name="token" value="<?= bin2hex(random_bytes(16)) ?>">
            <datalist id="tr-products">
                <?php foreach ($products as $p): ?><option value="<?= $h($p['name']) ?>"></option><?php endforeach; ?>
            </datalist>
            <div class="table-responsive">
                <table class="table table-sm" id="tr-lines">
                    <thead><tr><th>Item</th><th width="160">GTIN</th><th width="100">Qty</th><th width="160">Unit price (tax incl.)</th><th width="190">Tax label</th><th width="40"></th></tr></thead>
                    <tbody>
                        <tr>
                            <td><input name="name[]" class="form-control form-control-sm tr-name" list="tr-products" maxlength="250" required></td>
                            <td><input name="gtin[]" class="form-control form-control-sm tr-gtin" maxlength="14"></td>
                            <td><input name="qty[]" type="number" step="0.001" min="0.001" value="1" class="form-control form-control-sm" required></td>
                            <td><input name="price[]" type="number" step="0.01" min="0" class="form-control form-control-sm tr-price" required></td>
                            <td><select name="label[]" class="form-control form-control-sm" required>
                                <?php if ($defaultLabel === ''): ?><option value="">Choose a label</option><?php endif; ?><?php foreach ($rates as $label => $r): ?><option value="<?= $h($label) ?>"<?= (string)$label === $defaultLabel ? ' selected' : '' ?>><?= $h($label . ' - ' . $r['name'] . ' ' . $r['rate'] . '%') ?></option><?php endforeach; ?>
                            </select></td>
                            <td><button type="button" class="btn btn-sm btn-link text-danger tr-remove" title="Remove line">&times;</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="tr-add">Add line</button>
            <div class="form-row">
                <div class="form-group col-md-4"><label>Buyer TIN (optional)</label><input name="buyer_tin" class="form-control" maxlength="20"></div>
                <div class="form-group col-md-4"><label>Payment type</label>
                    <select name="payment_type" class="form-control">
                        <option value="cash">Cash</option><option value="card">Card</option><option value="check">Check</option><option value="wire">Wire transfer</option>
                        <option value="voucher">Voucher</option><option value="mobile">Mobile money</option><option value="other">Other</option>
                    </select></div>
            </div>
            <button type="submit" class="btn btn-danger">Sign training sale</button>
        </form>
    </div>
</div>
<?php endif; ?>
<div class="card">
    <div class="card-header"><h3 class="card-title">Training receipts</h3></div>
    <div class="card-body table-responsive">
        <table class="table table-sm table-bordered">
            <thead><tr><th>Date</th><th class="text-right">Total</th><th>Training sale</th><th>Training refund</th></tr></thead>
            <tbody>
            <?php if (!$sales): ?><tr><td colspan="4" class="text-muted text-center">No training sales yet.</td></tr><?php endif; ?>
            <?php foreach ($sales as [$s, $docs]): ?>
                <tr>
                    <td><?= $h($s['created_at']) ?></td>
                    <td class="text-right"><?= number_format((float)$s['total'], 2) ?></td>
                    <?php foreach (['sale', 'refund'] as $tx): $d = $docs[$tx] ?? null; ?>
                    <td>
                        <?php if ($d && $d['status'] === 'signed'): ?>
                            <?= $h($d['sdc_invoice_number']) ?>
                            <a class="btn btn-xs btn-outline-secondary ml-1" target="_blank" rel="noopener" href="invoices/fiscal_receipt.php?id=<?= (int)$d['id'] ?>">View / print</a>
                        <?php elseif ($d): ?>
                            <span class="text-warning">Not signed yet: <?= $h($d['error_message']) ?></span>
                            <?php if ($can && $on && $tx === 'refund'): ?><button type="button" class="btn btn-xs btn-primary tr-refund" data-id="<?= (int)$s['id'] ?>">Retry</button><?php endif; ?>
                        <?php elseif ($tx === 'refund' && $can && $on && ($docs['sale']['status'] ?? '') === 'signed'): ?>
                            <button type="button" class="btn btn-xs btn-outline-danger tr-refund" data-id="<?= (int)$s['id'] ?>">Training refund</button>
                        <?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
$(function () {
    var products = <?= json_encode(array_column($products, null, 'name') ?: new \stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    function send(action, data) {
        start_loader();
        $.ajax({ url: _base_url_ + 'classes/Master.php?f=' + action, method: 'POST', data: data, dataType: 'json',
            error: function () { alert_toast('An error occurred.', 'error'); end_loader(); },
            success: function (r) {
                if (r && r.status === 'success') { location.reload(); }
                else { alert_toast($('<div>').text((r && r.msg) || 'An error occurred.').html(), 'error'); end_loader(); }
            } });
    }
    $('#tr-add').on('click', function () {
        var row = $('#tr-lines tbody tr:first').clone();
        row.find('input').val('');
        row.find('input[name="qty[]"]').val(1);
        $('#tr-lines tbody').append(row);
    });
    $('#tr-lines').on('click', '.tr-remove', function () {
        if ($('#tr-lines tbody tr').length > 1) { $(this).closest('tr').remove(); }
    }).on('change', '.tr-name', function () {
        var p = products[this.value], row = $(this).closest('tr');
        if (p) { row.find('.tr-gtin').val(p.barcode || ''); row.find('.tr-price').val(p.selling_price); if (p.tax_label && row.find('select[name="label[]"] option[value="' + p.tax_label + '"]').length) { row.find('select[name="label[]"]').val(p.tax_label); } }
    });
    $('#training-form').on('submit', function (e) { e.preventDefault(); send('training_sale', $(this).serialize()); });
    $('.tr-refund').on('click', function () { send('training_refund', {id: $(this).data('id')}); });
});
</script>
