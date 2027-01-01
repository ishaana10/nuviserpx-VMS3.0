<?php
/** FRCS VMS connection for this company. Secrets are saved encrypted and never sent back to the page. */
$tenant_id = (int)$_settings->active_tenant_id();
$cfg = (new \App\Services\VmsSettingsService($conn))->get($tenant_id) ?? [];
$rates = (new \App\Services\FiscalisationService($conn))->taxRates($tenant_id);
$h = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$env = $cfg['environment'] ?? 'sandbox';

$uq = $conn->prepare("SELECT d.*, i.invoice_no, n.note_no, n.document_id FROM fiscal_documents d
    LEFT JOIN invoice_list i ON d.source_type = 'invoice' AND i.id = d.source_id AND i.tenant_id = d.tenant_id
    LEFT JOIN credit_notes n ON d.source_type = 'credit_note' AND n.id = d.source_id AND n.tenant_id = d.tenant_id
    WHERE d.tenant_id = ? AND d.status IN ('failed','pending') ORDER BY d.id DESC LIMIT 200");
$unsigned = [];
if ($uq) {
    $uq->bind_param('i', $tenant_id);
    $uq->execute();
    $unsigned = $uq->get_result()->fetch_all(MYSQLI_ASSOC);
}
?>
<div class="card card-outline card-warning shadow-sm">
    <div class="card-header"><h3 class="card-title font-weight-bold"><i class="fas fa-microchip text-warning mr-2"></i> FRCS VMS connection</h3></div>
    <div class="card-body">
        <form id="vms-form" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="for_tenant" value="<?= $tenant_id ?>">
            <div class="form-row">
                <div class="form-group col-md-3"><label>Environment</label>
                    <select name="environment" class="form-control">
                        <option value="sandbox" <?= $env === 'sandbox' ? 'selected' : '' ?>>Sandbox (testing)</option>
                        <option value="production" <?= $env === 'production' ? 'selected' : '' ?>>Production</option>
                    </select></div>
                <div class="form-group col-md-9"><label>V-SDC address</label>
                    <input type="url" name="vsdc_url" class="form-control" value="<?= $h($cfg['vsdc_url'] ?? \App\Services\VmsSettingsService::SANDBOX_URL) ?>"></div>
                <div class="form-group col-md-6"><label>Accredited POS number</label>
                    <?php if (trim((string)getenv('VMS_ACCREDITATION_NO')) !== ''): ?>
                    <input type="text" class="form-control" value="<?= $h(\App\Services\VmsSettingsService::posNumber('', '')) ?>" readonly>
                    <small class="text-muted">Set on the server. The same for every company.</small></div>
                    <?php else: ?>
                    <input type="text" name="pos_number" class="form-control" maxlength="60" value="<?= $h($cfg['pos_number'] ?? '') ?>" placeholder="Accreditation number/version (leave blank until accredited)"></div>
                    <?php endif; ?>
            </div>
            <div class="form-row">
                <div class="form-group col-md-4"><label>Certificate (.pfx)</label>
                    <input type="file" name="pfx" class="form-control-file" accept=".pfx,.p12">
                    <small class="text-muted"><?php if (!empty($cfg['pfx_enc'])): ?>Saved: <?= $h($cfg['cert_subject']) ?>, expires <?= $h(substr((string)$cfg['cert_expires_at'], 0, 10)) ?>. Choose a file only to replace it.<?php else: ?>No certificate saved.<?php endif; ?></small></div>
                <div class="form-group col-md-4"><label>Certificate password</label>
                    <input type="password" name="pfx_password" class="form-control" autocomplete="new-password" placeholder="<?= !empty($cfg['pfx_password_enc']) ? 'Saved (leave blank to keep)' : '' ?>"></div>
                <div class="form-group col-md-4"><label>PAC</label>
                    <input type="password" name="pac" class="form-control" maxlength="32" autocomplete="new-password" placeholder="<?= !empty($cfg['pac_enc']) ? 'Saved (leave blank to keep)' : '' ?>"></div>
            </div>
            <div class="form-group"><label>FRCS authority certificate (.cer, optional)</label>
                <input type="file" name="ca_cer" class="form-control-file" accept=".cer,.crt,.pem">
                <small class="text-muted"><?= !empty($cfg['ca_pem']) ? 'One is saved.' : 'Only needed if this server does not already trust the FRCS certificate.' ?></small></div>
            <div class="custom-control custom-switch mb-3">
                <input type="checkbox" class="custom-control-input" id="vms_enabled" name="enabled" value="1" <?= !empty($cfg['enabled']) ? 'checked' : '' ?>>
                <label class="custom-control-label" for="vms_enabled">Sign invoices and credit notes with FRCS</label>
                <small class="form-text text-muted">In production, signing is always on. After the first production sale, the company cannot go back to the sandbox.</small>
            </div>
            <div class="custom-control custom-switch mb-3">
                <input type="checkbox" class="custom-control-input" id="vms_accept_external" name="accept_external" value="1" <?= !empty($cfg['accept_external']) ? 'checked' : '' ?>>
                <label class="custom-control-label" for="vms_accept_external">Accept sales already signed by another system</label>
                <small class="form-text text-muted">For a point of sale that signs with FRCS itself and then sends the sale here through the API. The ERP records its fiscal number and never signs that sale or its refunds: refunds are made in the system that signed it.</small>
            </div>
            <button type="submit" class="btn btn-primary font-weight-bold"><i class="fas fa-save mr-1"></i> Save</button>
            <button type="button" class="btn btn-outline-secondary ml-1" id="vms-test"><i class="fas fa-sync mr-1"></i> Test connection / refresh tax labels</button>
        </form>

        <h5 class="font-weight-bold border-top pt-3 mt-4">Tax labels from FRCS</h5>
        <?php if ($rates): ?>
        <table class="table table-sm w-auto"><thead><tr><th>Label</th><th>Name</th><th class="text-right">Rate</th></tr></thead><tbody>
            <?php foreach ($rates as $label => $r): ?><tr><td><?= $h($label) ?></td><td><?= $h($r['name'] ?? '') ?></td><td class="text-right"><?= $h((float)($r['rate'] ?? 0)) ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <p class="small text-muted">Read <?= $h($cfg['tax_rates_at'] ?? '') ?></p>
        <?php else: ?><p class="text-muted">Not read yet. Save the settings, then test the connection.</p><?php endif; ?>

        <h5 class="font-weight-bold border-top pt-3 mt-4">Waiting for FRCS</h5>
        <p class="small text-muted">Anything FRCS has not signed stays in this queue and is tried again by itself: after 1, 5, 15, 30 and then every 60 minutes when FRCS cannot be reached, and every 6 hours when something needs fixing.
            <?php if (!empty($cfg['queue_run_at'])): ?>The scheduled job last ran <?= $h($cfg['queue_run_at']) ?>.<?php else: ?><span class="text-danger">The scheduled job (cron/fiscal_retry.php) has not run yet. Until it does, the queue only moves while someone has the invoice list open.</span><?php endif; ?></p>
        <div class="table-responsive"><table class="table table-sm table-hover">
            <thead><tr><th>Document</th><th>Type</th><th>Status</th><th>Why</th><th>Attempts</th><th>Next try</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($unsigned as $d): $invId = $d['source_type'] === 'invoice' ? (int)$d['source_id'] : (int)$d['document_id']; ?>
                <tr>
                    <td><?php if ($d['source_type'] === 'sales_order'): ?><a href="./?page=sales_orders/view&id=<?= (int)$d['source_id'] ?>">Pro forma, order #<?= (int)$d['source_id'] ?></a><?php elseif ($d['source_type'] === 'training'): ?><a href="./?page=invoices/training">Training sale #<?= (int)$d['source_id'] ?></a><?php else: ?><a href="./?page=invoices/view&id=<?= $invId ?>"><?= $h($d['invoice_no'] ?? $d['note_no'] ?? ('#' . $d['source_id'])) ?></a><?php endif; ?></td>
                    <td><?= $h($d['invoice_type'] . ' ' . $d['transaction_type']) ?></td>
                    <td><span class="badge badge-<?= (int)$d['needs_action'] ? 'danger' : 'warning' ?>"><?= (int)$d['needs_action'] ? 'Needs attention' : 'Queued' ?></span></td>
                    <td><?= $h($d['error_message']) ?></td>
                    <td><?= (int)$d['attempts'] ?></td>
                    <td class="text-nowrap"><?= $h($d['next_retry_at'] ?? 'now') ?></td>
                    <td><button type="button" class="btn btn-xs btn-outline-primary vms-retry" data-id="<?= (int)$d['id'] ?>">Retry</button></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$unsigned): ?><tr><td colspan="7" class="text-center text-muted py-3">Everything sent to FRCS is signed.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
</div>
<script>
$(function () {
    var send = function (f, data, extra) {
        start_loader();
        $.ajax($.extend({ url: _base_url_ + 'classes/Master.php?f=' + f, method: 'POST', data: data, dataType: 'json',
            error: function () { alert_toast('An error occurred.', 'error'); end_loader(); },
            success: function (r) {
                if (r && r.status === 'success') { alert_toast(r.msg, 'success'); setTimeout(function () { location.reload(); }, 1000); }
                else { alert_toast($('<div>').text((r && r.msg) || 'An error occurred.').html(), 'error'); end_loader(); }
            } }, extra || {}));
    };
    $('#vms-form').on('submit', function (e) { e.preventDefault(); send('save_tenant_vms_settings', new FormData(this), {processData: false, contentType: false, cache: false}); });
    $('#vms-test').on('click', function () { send('test_vms_connection', {}); });
    $('.vms-retry').on('click', function () { send('retry_fiscal_document', {id: $(this).data('id')}); });
});
</script>
