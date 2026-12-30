<?php
/** Import sales from a CSV file: check it, then invoice the sales that passed. */
use App\Services\SalesImportService;

if (!$_settings->can_access('invoices_create')) {
    echo '<div class="alert alert-warning">You need permission to create invoices to import sales.</div>';
    return;
}
?>
<div class="card card-outline card-primary shadow-sm rounded-0">
    <div class="card-header">
        <h3 class="card-title font-weight-bold"><i class="fas fa-file-import text-primary mr-2"></i> Import Sales</h3>
        <div class="card-tools"><a href="./?page=invoices" class="btn btn-flat btn-default btn-sm"><i class="fas fa-arrow-left"></i> Sales Invoices</a></div>
    </div>
    <div class="card-body">
        <form id="sales-import-frm" enctype="multipart/form-data">
            <div class="row">
                <div class="col-md-4 form-group">
                    <label class="text-sm" for="price_mode">Prices in the file</label>
                    <select name="price_mode" id="price_mode" class="form-control form-control-sm">
                        <option value="inclusive">Include VAT</option>
                        <option value="exclusive">Exclude VAT (VAT is added)</option>
                        <option value="none">No tax (0% Exempt)</option>
                    </select>
                </div>
                <div class="col-md-6 form-group">
                    <label class="text-sm" for="csv">CSV file (up to 1 MB, <?= SalesImportService::MAX_LINES ?> lines, <?= SalesImportService::MAX_SALES ?> sales)</label>
                    <input type="file" name="csv" id="csv" accept=".csv,.txt" class="form-control form-control-sm p-1">
                </div>
                <div class="col-md-2 form-group d-flex align-items-end">
                    <button type="button" class="btn btn-sm btn-outline-secondary btn-flat btn-block" id="btn-template"><i class="fas fa-download mr-1"></i> Template</button>
                </div>
            </div>
            <div class="mb-2">
                <button type="button" class="btn btn-sm btn-primary btn-flat" id="btn-preview"><i class="fas fa-search mr-1"></i> Check file</button>
                <button type="button" class="btn btn-sm btn-success btn-flat" id="btn-import" disabled><i class="fas fa-check mr-1"></i> Import sales that passed</button>
                <small class="text-muted ml-2">Check the file first. Nothing is saved until you import.</small>
            </div>
        </form>
        <p class="text-xs text-muted mb-1">One row per item sold. Rows with the same <b>sale_ref</b> make one invoice. Required columns: <b>sale_ref, article, quantity, price</b>.
            Optional: <b>discount</b> (%), <b>tax_rate</b> (%), <b>tax_label</b>, <b>customer</b> (code or name; empty is a walk-in sale),
            <b>payment_type</b> (cash, card, cheque, bank transfer, voucher, mobile money or other), <b>date</b> (YYYY-MM-DD or DD/MM/YYYY; empty is today).</p>
        <p class="text-xs text-muted mb-0"><b>article</b> is the product code (SKU) or barcode. A sale reference is used once: importing the same file again does not invoice or sign it twice.
            Each sale is posted as an unpaid invoice; record the money with Record Receipt.</p>
        <div id="result" class="mt-3" aria-live="polite"></div>
    </div>
</div>
<script>
$(function(){
    var ready = false;
    function esc(s){ return $('<div>').text(s == null ? '' : s).html(); }
    function reset(){ ready = false; $('#btn-import').prop('disabled', true); }
    $('#btn-template').click(function(){
        var text = 'sale_ref,article,quantity,price,discount,tax_rate,tax_label,customer,payment_type,date\r\n'
            + 'POS-0001,PRODUCT-CODE,2,11.50,,,,,cash,\r\n';
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['﻿' + text], {type: 'text/csv'}));
        a.download = 'sales_import_template.csv';
        document.body.appendChild(a); a.click(); a.remove();
    });
    $('#csv, #price_mode').on('change', reset);
    function send(dry){
        if (!$('#csv')[0].files.length) { alert_toast('Choose a CSV file first.', 'warning'); return; }
        var fd = new FormData($('#sales-import-frm')[0]);
        fd.append('dry_run', dry ? 1 : '');
        reset();
        start_loader();
        $.ajax({
            url: _base_url_ + 'classes/Master.php?f=import_sales',
            method: 'POST', data: fd, contentType: false, processData: false, dataType: 'json',
            error: function(){ end_loader(); $('#result').html('<div class="alert alert-danger">No answer from the server. Check the invoice list, then import the same file again: sales already imported are not repeated.</div>'); },
            success: function(r){
                end_loader();
                if (r.status !== 'success') { $('#result').html('<div class="alert alert-danger">' + esc(r.msg) + '</div>'); return; }
                var c = r.counts, badge = {'new':'info', 'created':'success', 'exists':'secondary', 'error':'danger', 'failed':'danger', 'not_done':'warning'};
                var word = {'new':'Ready', 'created':'Invoiced', 'exists':'Already imported', 'error':'Problem', 'failed':'Failed', 'not_done':'Not started'};
                var html = '<div class="alert alert-' + (c.error || c.failed || c.not_done ? 'warning' : 'success') + ' py-2">' + esc(r.msg) + '</div>';
                if (r.unknown.length) html += '<p class="text-xs text-muted">Columns not used: ' + r.unknown.map(esc).join(', ') + '</p>';
                html += '<div class="table-responsive" style="max-height:480px;overflow:auto"><table class="table table-sm table-bordered"><thead><tr><th>Sale</th><th>Row</th><th>Article</th><th>Item</th><th class="text-right">Qty</th><th class="text-right">Price</th><th class="text-right">Sale total</th><th>Result</th><th>Notes</th></tr></thead><tbody>';
                r.sales.forEach(function(s){
                    s.lines.forEach(function(l, i){
                        var notes = l.messages.concat(i === 0 ? s.messages : []);
                        var no = s.invoice_id ? '<br><a href="./?page=invoices/view&id=' + parseInt(s.invoice_id, 10) + '">' + esc(s.invoice_no) + '</a>' : '';
                        html += '<tr><td>' + (i === 0 ? esc(s.ref) : '') + '</td><td>' + parseInt(l.line, 10) + '</td><td>' + esc(l.article) + '</td><td>' + esc(l.name) + '</td><td class="text-right">' + esc(l.qty) + '</td><td class="text-right">' + esc(l.price) + '</td>'
                            + '<td class="text-right">' + (i === 0 && s.total !== null ? Number(s.total).toFixed(2) : '') + '</td><td>' + (i === 0 ? '<span class="badge badge-' + badge[s.status] + '">' + word[s.status] + '</span>' + no : '') + '</td><td class="text-xs">' + notes.map(esc).join('<br>') + '</td></tr>';
                    });
                });
                $('#result').html(html + '</tbody></table></div>');
                ready = dry ? c['new'] > 0 : false;
                $('#btn-import').prop('disabled', !ready);
            }
        });
    }
    $('#btn-preview').click(function(){ send(true); });
    $('#btn-import').click(function(){ if (ready) { nvConfirm('Invoice the sales that passed? Sales with a problem are left out.', function () { send(false); }); } });
});
</script>
