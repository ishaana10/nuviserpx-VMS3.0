<?php
require_once(__DIR__ . '/../../config.php');

$tenant_id = $_settings->active_tenant_id();
$default_tax_rate = number_format((new \App\Services\TaxService($conn, $_settings))->defaultRate('sale'), 2, '.', '');
$default_tax_pct = (float)$default_tax_rate . '%'; // for the labels; the script below follows the rates on the lines
// Fiscal signing: empty unless the company has it switched on.
$fiscal = new \App\Services\FiscalisationService($conn);
$fiscal_on = $fiscal->enabled((int)$_settings->active_tenant_id());
$fiscal_labels = $fiscal_on ? $fiscal->taxRates((int)$_settings->active_tenant_id()) : [];
$fiscal_select = static function (string $chosen) use ($fiscal_labels): string {
    $h = '<select name="item_tax_label[]" class="form-control form-control-modern mt-1 fiscal-label" title="FRCS tax label"><option value="">FRCS label: auto</option>';
    foreach ($fiscal_labels as $label => $r) {
        $h .= '<option value="' . htmlspecialchars((string)$label) . '"' . ((string)$label === $chosen ? ' selected' : '') . '>'
            . htmlspecialchars($label . ' - ' . $r['name'] . ' ' . (float)$r['rate'] . '%') . '</option>';
    }
    return $h . '</select>';
};

if(isset($_GET['id']) && is_numeric($_GET['id']) && $_GET['id'] > 0){
    $inv_id_clean = intval($_GET['id']);
    $qry = $conn->query("SELECT * from `invoice_list` where id = '{$inv_id_clean}' and tenant_id = '{$tenant_id}' ");
    if($qry->num_rows > 0){
        foreach($qry->fetch_assoc() as $k => $v){
            $$k=$v;
        }
    }
}

// New invoices and drafts can be saved as a draft or posted; an invoice that is already posted is only ever saved as is.
$nv_is_posted_edit = isset($id) && (($status ?? '') !== 'draft');
// Cash sale: post and take full payment in one step (new invoices and drafts).
$nv_cash_sale = !$nv_is_posted_edit && $_settings->can_access('invoices_create') && $_settings->can_access('payments_create')
    && (!isset($id) || $_settings->can_access('invoices_edit'));

// Clone: start a new invoice from an existing one (same customer, lines, notes and terms; new number, dates and no payments).
$clone_of = null;
if (!isset($id) && isset($_GET['clone']) && is_numeric($_GET['clone']) && $_GET['clone'] > 0) {
    $cl = $conn->query("SELECT * FROM `invoice_list` WHERE id = '" . intval($_GET['clone']) . "' AND tenant_id = '{$tenant_id}' LIMIT 1");
    if ($cl && ($src = $cl->fetch_assoc())) {
        $clone_of = (int)$src['id'];
        $clone_no = $src['invoice_no'];
        $terms_days = max(0, (int)round((strtotime($src['due_date'] ?: $src['invoice_date']) - strtotime($src['invoice_date'])) / 86400));
        foreach (['party_id', 'reference', 'currency', 'fx_rate', 'tax_type', 'notes', 'discount'] as $k) {
            if (array_key_exists($k, $src)) { $$k = $src[$k]; }
        }
        $invoice_date = date('Y-m-d');
        $due_date = date('Y-m-d', strtotime("+{$terms_days} days"));
        unset($fx_rate); // the rate on the new date applies
    }
}

$fx_svc = new \App\Services\FxService($conn, $_settings);
$fx_base = $fx_svc->baseCurrency();
$fx_currencies = $fx_svc->foreignCurrencies();

// Fetch products for line item dropdowns
$products_qry = $conn->query("SELECT * FROM `product_list` WHERE tenant_id = '{$tenant_id}' AND delete_flag = 0 AND status = 1 AND is_sold = 1 ORDER BY name ASC");
$products = [];
while($pr = $products_qry->fetch_assoc()){
    $products[$pr['id']] = $pr;
}

// Fetch GL accounts for line item accounting
$accounts_qry = $conn->query("SELECT * FROM `account_list` WHERE tenant_id = '{$tenant_id}' AND delete_flag = 0 AND status = 1 ORDER BY name ASC");
$accounts = [];
while($ac = $accounts_qry->fetch_assoc()){
    $accounts[] = $ac;
}
?>

<style>
.invoice-builder-card {
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 4px 12px rgba(0,0,0,0.03);
    background: #ffffff;
}

.invoice-header-bar {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 16px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-radius: 12px 12px 0 0;
}

.invoice-header-title {
    font-size: 1.25rem;
    font-weight: 700;
    color: #0f172a;
    margin: 0;
}

.form-label-custom {
    font-size: 0.82rem;
    font-weight: 600;
    color: #475569;
    margin-bottom: 5px;
}

.form-control-modern {
    border-radius: 6px;
    border: 1px solid #cbd5e1;
    font-size: 0.88rem;
    padding: 6px 10px;
    height: auto;
}

.form-control-modern:focus {
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
}

.items-table th {
    background-color: #f1f5f9;
    color: #334155;
    font-size: 0.8rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 10px;
    border-bottom: 1px solid #cbd5e1;
}

.items-table td {
    padding: 8px 6px;
    vertical-align: middle;
}

.items-table .fiscal-label { width: 100%; }
/* The column widths on the header hold, so a long item name or label cannot squeeze quantity and price. */
@media (min-width: 768px) {
    #items-table { table-layout: fixed; min-width: 940px; }
    #items-table .select2-container { width: 100% !important; }
    #items-table .qty, #items-table .disc_pct, #items-table .fiscal-label { padding-left: 4px; padding-right: 4px; }
}

/* Phones: each invoice line is a stacked card, so nothing scrolls sideways. */
@media (max-width: 767px) {
    #items-table thead { display: none; }
    #items-table, #items-table tbody { display: block; width: 100%; }
    #items-table tbody tr.item-row {
        display: grid; grid-template-columns: 1fr 1fr; gap: 6px 10px;
        border: 1px solid #cbd5e1; border-radius: 8px; padding: 10px; margin-bottom: 12px; background: #fff;
    }
    #items-table tbody tr.item-row td { display: block; border: 0; padding: 0; width: auto !important; }
    #items-table tbody tr.item-row td:nth-child(1), #items-table tbody tr.item-row td:nth-child(2) { grid-column: 1 / -1; }
    #items-table tbody tr.item-row td:nth-child(8) { grid-column: 1 / -1; text-align: right; }
    #items-table tbody tr.item-row td:not(:last-child)::before {
        display: block; font-size: 0.7rem; font-weight: 700; color: #64748b; margin-bottom: 2px;
    }
    #items-table tbody tr.item-row td:nth-child(1)::before { content: 'Item'; }
    #items-table tbody tr.item-row td:nth-child(2)::before { content: 'Description'; }
    #items-table tbody tr.item-row td:nth-child(3)::before { content: 'Qty'; }
    #items-table tbody tr.item-row td:nth-child(4)::before { content: 'Price'; }
    #items-table tbody tr.item-row td:nth-child(5)::before { content: 'Disc (%)'; }
    #items-table tbody tr.item-row td:nth-child(6)::before { content: 'Tax rate'; }
    #items-table tbody tr.item-row td:nth-child(7)::before { content: 'Amount'; }
}

.payment-badge-box {
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 8px;
    padding: 8px 12px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.82rem;
    color: #1d4ed8;
    font-weight: 600;
}

.totals-card {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 18px 24px;
}
</style>

<div class="invoice-builder-card mb-4">
    <!-- Header Banner Bar -->
    <div class="invoice-header-bar">
        <h3 class="invoice-header-title">
            <i class="fas fa-file-invoice text-primary mr-2"></i>
            <?php echo isset($id) ? 'Edit Sales Invoice #'.$invoice_no : ($clone_of ? 'New invoice, copied from #'.htmlspecialchars($clone_no) : 'Set Up New Sales Invoice') ?>
        </h3>
        <div class="d-flex align-items-center gap-2">
            <a href="./?page=invoices" class="btn btn-sm btn-outline-secondary font-weight-bold mr-2">
                <i class="fas fa-times mr-1"></i> Cancel / Skip
            </a>
            <?php // With FRCS signing on, only the signed invoice is printed, never the edit form.
            if (!(new \App\Services\FiscalisationService($conn))->enabled((int)$_settings->active_tenant_id())): ?>
            <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" onclick="window.print()">
                <i class="fas fa-print mr-1"></i> Print Preview
            </button>
            <?php else: ?>
            <style>@media print { body * { visibility: hidden !important; } }</style>
            <?php endif; ?>
        </div>
    </div>

    <div class="p-4">
        <form action="" id="invoice-form" enctype="multipart/form-data">
            <input type="hidden" name="id" value="<?php echo isset($id) ? $id : '' ?>">
            <input type="hidden" name="status" id="inv_status" value="">

            <!-- First Form Row: Contact, Issue Date, Due Date, Invoice Number, Reference -->
            <div class="row mb-3">
                <!-- Customer / Contact -->
                <div class="col-lg-3 col-md-6 form-group">
                    <div class="d-flex justify-content-between align-items-center">
                        <label for="party_id" class="form-label-custom">Customer / Contact <span class="text-danger">*</span></label>
                        <button type="button" class="btn btn-xs btn-link p-0 text-primary font-weight-bold" id="btn_open_customer_modal">
                            <i class="fas fa-plus-circle mr-1"></i> Add Customer
                        </button>
                    </div>
                    <select name="party_id" id="party_id" class="form-control form-control-modern select2" required>
                        <option value="" disabled <?php echo !isset($party_id) ? 'selected' : '' ?>></option>
                        <?php
                        $parties = $conn->query("SELECT * FROM `party_list` WHERE tenant_id = '{$tenant_id}' AND delete_flag = 0 ORDER BY name ASC");
                        while($p = $parties->fetch_assoc()):
                        ?>
                        <option value="<?php echo $p['id'] ?>"<?php echo strcasecmp(trim($p['name']), \App\Services\CashSaleService::WALK_IN) === 0 ? ' data-walkin="1"' : '' ?> data-limit="<?php echo isset($p['credit_limit']) ? htmlspecialchars((string)$p['credit_limit']) : '' ?>" data-terms="<?php echo isset($p['payment_terms_days']) ? (int)$p['payment_terms_days'] : '' ?>" <?php echo isset($party_id) && $party_id == $p['id'] ? 'selected' : '' ?>>
                            <?php echo htmlspecialchars($p['name']) . ($p['party_code'] ? ' ('.$p['party_code'].')' : '') ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                    <?php if ($nv_cash_sale): ?>
                    <button type="button" class="btn btn-xs btn-link p-0 text-success font-weight-bold" id="btn_walk_in">
                        <i class="fas fa-walking mr-1"></i> Walk-in customer
                    </button>
                    <?php endif; ?>
                    <small class="text-muted d-block" id="credit_hint"></small>
                    <?php if ($_settings->can_access('settings_manage')): ?>
                    <label class="text-sm mt-1 mb-0 d-none" id="credit_override_box"><input type="checkbox" name="credit_override" value="1"> Allow over credit limit</label>
                    <?php endif; ?>
                </div>

                <!-- Issue Date -->
                <div class="col-lg-2 col-md-3 form-group">
                    <label for="invoice_date" class="form-label-custom">Issue Date <span class="text-danger">*</span></label>
                    <input type="date" name="invoice_date" id="invoice_date" class="form-control form-control-modern" value="<?php echo isset($invoice_date) ? $invoice_date : date('Y-m-d'); ?>" required/>
                </div>

                <!-- Due Date -->
                <div class="col-lg-2 col-md-3 form-group">
                    <label for="due_date" class="form-label-custom">Due Date <span class="text-danger">*</span></label>
                    <input type="date" name="due_date" id="due_date" class="form-control form-control-modern" value="<?php echo isset($due_date) ? $due_date : date('Y-m-d', strtotime('+30 days')); ?>" required/>
                </div>

                <!-- Invoice Number -->
                <div class="col-lg-2 col-md-6 form-group">
                    <label for="invoice_no" class="form-label-custom">Invoice Number <span class="text-danger">*</span></label>
                    <input type="text" name="invoice_no" id="invoice_no" class="form-control form-control-modern font-weight-bold" value="<?php echo isset($invoice_no) ? $invoice_no : ''; ?>" placeholder="Automatic (next number)"/>
                </div>

                <!-- Reference -->
                <div class="col-lg-3 col-md-6 form-group">
                    <label for="reference" class="form-label-custom">Reference / PO #</label>
                    <input type="text" name="reference" id="reference" class="form-control form-control-modern" placeholder="e.g. PO-98421" value="<?php echo isset($reference) ? htmlspecialchars($reference) : ''; ?>"/>
                </div>
            </div>

            <!-- Second Form Row: Currency, Amounts Are, Online Payments Banner -->
            <div class="row align-items-center mb-4 pb-3 border-bottom">
                <div class="col-md-3 form-group mb-md-0">
                    <label for="currency" class="form-label-custom">Currency</label>
                    <select name="currency" id="currency" class="form-control form-control-modern" <?php echo (!empty($currency) && (float)($paid_amount ?? 0) + (float)($credited_amount ?? 0) > 0) ? 'data-locked="1"' : '' ?>>
                        <option value="<?php echo htmlspecialchars($fx_base) ?>"><?php echo htmlspecialchars($fx_base) ?> (company currency)</option>
                        <?php foreach($fx_currencies as $fc): ?>
                        <option value="<?php echo htmlspecialchars($fc['code']) ?>" <?php echo (!empty($currency) && strtoupper($currency) === strtoupper($fc['code'])) ? 'selected' : '' ?>><?php echo htmlspecialchars($fc['code'] . ' - ' . $fc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div id="fx_rate_box" class="mt-2" style="display:none">
                        <input type="number" step="any" min="0" name="fx_rate" id="fx_rate" class="form-control form-control-modern" placeholder="Rate (blank = rate on invoice date)" value="<?php echo !empty($fx_rate) ? htmlspecialchars(rtrim(rtrim((string)$fx_rate, '0'), '.')) : '' ?>">
                        <small class="text-muted">1 <span class="fx-cur-name"></span> = ? <?php echo htmlspecialchars($fx_base) ?>. Amounts on this invoice are in <span class="fx-cur-name"></span>.</small>
                    </div>
                </div>

                <div class="col-md-3 form-group mb-md-0">
                    <label for="tax_type" class="form-label-custom">Amounts Are</label>
                    <?php
                    // How this invoice (or the one copied) was entered. Older ones are worked out from their totals.
                    $tax_mode = (string)($tax_type ?? '');
                    $from_id = (int)($id ?? $clone_of ?? 0);
                    if ($tax_mode === '' && $from_id > 0) {
                        $m = $conn->query('SELECT i.total, i.tax_amount, i.discount, SUM(t.qty * t.unit_price * (1 - t.discount_pct / 100)) entered, MAX(t.tax_rate) rate
                            FROM invoice_list i JOIN invoice_items t ON t.invoice_id = i.id WHERE i.id = ' . $from_id . ' AND i.tenant_id = ' . (int)$_settings->active_tenant_id() . ' GROUP BY i.id');
                        $m = $m ? $m->fetch_assoc() : null;
                        if ($m && (float)$m['tax_amount'] == 0.0) {
                            $tax_mode = (float)$m['rate'] > 0 ? 'none' : 'exclusive';
                        } elseif ($m && abs((float)$m['entered'] - (float)$m['discount'] - (float)$m['total']) < 0.05) {
                            $tax_mode = 'inclusive';
                        }
                    }
                    ?>
                    <select name="tax_type" id="tax_type" class="form-control form-control-modern">
                        <option value="exclusive">Tax exclusive (<?= $default_tax_pct ?> VAT added)</option>
                        <option value="inclusive"<?= $tax_mode === 'inclusive' ? ' selected' : '' ?>>Tax inclusive (VAT included)</option>
                        <option value="none"<?= $tax_mode === 'none' ? ' selected' : '' ?>>No tax (0% Exempt)</option>
                    </select>
                </div>
            </div>

            <?php if($fiscal_on): ?>
            <div class="row mb-3">
                <div class="col-md-3 form-group mb-0">
                    <label for="fiscal_payment_type" class="form-label-custom">How it is paid (FRCS)</label>
                    <select name="fiscal_payment_type" id="fiscal_payment_type" class="form-control form-control-modern">
                        <?php $pay_types = ['other' => 'On account / other', 'cash' => 'Cash', 'card' => 'Card', 'check' => 'Cheque', 'wire' => 'Bank transfer', 'voucher' => 'Voucher', 'mobile' => 'Mobile money']; ?>
                        <?php foreach($pay_types + ['split' => 'Split payment (several methods)'] as $k => $v): ?>
                        <option value="<?= $k ?>" <?= ($fiscal_payment_type ?? 'other') === $k ? 'selected' : '' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 form-group mb-0">
                    <label for="buyer_tin" class="form-label-custom">Buyer TIN (this sale)</label>
                    <input type="text" name="buyer_tin" id="buyer_tin" maxlength="20" class="form-control form-control-modern" value="<?= htmlspecialchars((string)($buyer_tin ?? ''), ENT_QUOTES) ?>" placeholder="Customer's TIN if empty">
                </div>
                <div class="col-md-3 form-group mb-0">
                    <label for="buyer_cost_center" class="form-label-custom">Buyer cost centre</label>
                    <input type="text" name="buyer_cost_center" id="buyer_cost_center" maxlength="50" class="form-control form-control-modern" value="<?= htmlspecialchars((string)($buyer_cost_center ?? ''), ENT_QUOTES) ?>" placeholder="Optional">
                </div>
                <div class="col-md-6 form-group mb-0 d-none" id="split_box">
                    <label class="form-label-custom">Split payment</label>
                    <div id="split_rows">
                        <?php $split_saved = \App\Support\SplitPayment::stored($fiscal_payments ?? '');
                        foreach (array_pad($split_saved, 2, ['type' => '', 'amount' => '']) as $sp): ?>
                        <div class="d-flex mb-1 split-row">
                            <select name="payment_split_type[]" class="form-control form-control-modern mr-2" aria-label="Payment method">
                                <?php foreach($pay_types as $k => $v): ?>
                                <option value="<?= $k ?>" <?= ($sp['type'] ?: 'cash') === $k ? 'selected' : '' ?>><?= $v ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="number" step="0.01" min="0" name="payment_split_amount[]" class="form-control form-control-modern text-right split-amount" placeholder="Amount" aria-label="Amount" value="<?= $sp['amount'] === '' ? '' : number_format((float)$sp['amount'], 2, '.', '') ?>">
                            <button type="button" class="btn btn-xs btn-outline-danger ml-2 split-remove" title="Remove"><i class="fas fa-trash"></i></button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn btn-xs btn-link p-0 font-weight-bold" id="split_add"><i class="fas fa-plus mr-1"></i> Add payment method</button>
                    <small class="text-muted ml-2" id="split_left"></small>
                </div>
            </div>
            <?php endif; ?>

            <!-- Line Items Table Section -->
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="font-weight-bold text-navy m-0"><i class="fas fa-list mr-1"></i> Line Items</h6>
                <div>
                    <button type="button" class="btn btn-xs btn-outline-primary font-weight-bold mr-1" id="btn_open_manage_items">
                        <i class="fas fa-edit mr-1"></i> Option to Edit Item List
                    </button>
                    <button type="button" class="btn btn-xs btn-success font-weight-bold" id="btn_open_product_modal">
                        <i class="fas fa-plus-circle mr-1"></i> + Create New Item
                    </button>
                </div>
            </div>

            <div class="input-group mb-2" style="max-width: 34rem;">
                <input type="text" id="nv_scan" class="form-control form-control-modern" list="nv_scan_list" autocomplete="off" aria-label="Scan barcode or type item name" placeholder="Scan barcode or type item name, then press Enter">
                <div class="input-group-append">
                    <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" id="nv_scan_add"><i class="fas fa-barcode mr-1"></i> Add item</button>
                </div>
            </div>
            <datalist id="nv_scan_list">
                <?php foreach($products as $pr): ?><option value="<?php echo htmlspecialchars($pr['name']) ?>"></option><?php endforeach; ?>
            </datalist>

            <div class="table-responsive mb-3">
                <table class="table table-bordered items-table" id="items-table">
                    <thead>
                        <tr>
                            <th width="24%">Item / Product</th>
                            <th width="16%">Description</th>
                            <th width="8%" class="text-center">Qty</th>
                            <th width="12%" class="text-right">Price</th>
                            <th width="8%" class="text-center">Disc (%)</th>
                            <th width="16%" class="text-center">Tax Rate</th>
                            <th width="12%" class="text-right">Amount<?php echo $_settings->currency_tag() ?></th>
                            <th width="4%" class="text-center"><i class="fas fa-cog"></i></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        if(isset($id) || $clone_of):
                            $items = $conn->query("SELECT * FROM `invoice_items` WHERE invoice_id = '" . (isset($id) ? $id : $clone_of) . "' ORDER BY id ASC");
                            while($item = $items->fetch_assoc()):
                        ?>
                        <tr class="item-row">
                            <td>
                                <select name="product_id[]" class="form-control form-control-modern product-select mb-1">
                                    <option value=""></option>
                                    <option value="__new_item__" class="font-weight-bold text-primary">+ Create new item...</option>
                                    <?php foreach($products as $pid => $pr): ?>
                                        <option value="<?php echo $pid ?>" <?php echo (isset($item['product_id']) && $item['product_id'] == $pid) ? 'selected' : '' ?> data-price="<?php echo $pr['selling_price'] ?>" data-desc="<?php echo htmlspecialchars($pr['description']) ?>" data-code="<?php echo htmlspecialchars($pr['product_code']) ?>" data-barcode="<?php echo htmlspecialchars((string)($pr['barcode'] ?? '')) ?>"<?php echo \App\Support\ProductTax::attrs($fiscal_labels, $pr) ?>>
                                            <?php echo htmlspecialchars($pr['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="text" name="item_name[]" class="form-control form-control-modern item-name" placeholder="Item Name" value="<?php echo htmlspecialchars($item['item_name']) ?>" required>
                            </td>
                            <td><input type="text" name="item_desc[]" class="form-control form-control-modern" placeholder="Description" value="<?php echo htmlspecialchars($item['description']) ?>"></td>
                            <td><input type="number" step="any" name="item_qty[]" class="form-control form-control-modern text-center calc-item qty" value="<?php echo $item['qty'] ?>" required></td>
                            <td><input type="number" step="any" name="item_price[]" class="form-control form-control-modern text-right calc-item price" value="<?php echo $item['unit_price'] ?>" required></td>
                            <td><input type="number" step="any" name="item_discount_pct[]" class="form-control form-control-modern text-center calc-item disc_pct" value="<?php echo number_format((float)($item['discount_pct'] ?? 0), 2, '.', '') ?>"></td>
                            <td><input type="number" step="any" name="item_tax_rate[]" class="form-control form-control-modern text-center calc-item tax_rate" value="<?php echo $item['tax_rate'] ?>"><?php if($fiscal_on) echo $fiscal_select((string)($item['tax_label'] ?? '')); ?></td>
                            <td><input type="number" step="any" name="item_amount[]" class="form-control form-control-modern text-right amount bg-light font-weight-bold" value="<?php echo $item['amount'] ?>" readonly></td>
                            <td class="text-center align-middle"><button type="button" class="btn btn-xs btn-outline-danger remove_row"><i class="fas fa-trash"></i></button></td>
                        </tr>
                        <?php
                            endwhile;
                        else:
                        ?>
                        <tr class="item-row">
                            <td>
                                <select name="product_id[]" class="form-control form-control-modern product-select mb-1">
                                    <option value=""></option>
                                    <option value="__new_item__" class="font-weight-bold text-primary">+ Create new item...</option>
                                    <?php foreach($products as $pid => $pr): ?>
                                        <option value="<?php echo $pid ?>" data-price="<?php echo $pr['selling_price'] ?>" data-desc="<?php echo htmlspecialchars($pr['description']) ?>" data-code="<?php echo htmlspecialchars($pr['product_code']) ?>" data-barcode="<?php echo htmlspecialchars((string)($pr['barcode'] ?? '')) ?>"<?php echo \App\Support\ProductTax::attrs($fiscal_labels, $pr) ?>>
                                            <?php echo htmlspecialchars($pr['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="text" name="item_name[]" class="form-control form-control-modern item-name" placeholder="Item / Service Name" required>
                            </td>
                            <td><input type="text" name="item_desc[]" class="form-control form-control-modern" placeholder="Optional description"></td>
                            <td><input type="number" step="any" name="item_qty[]" class="form-control form-control-modern text-center calc-item qty" value="1" required></td>
                            <td><input type="number" step="any" name="item_price[]" class="form-control form-control-modern text-right calc-item price" value="0.00" required></td>
                            <td><input type="number" step="any" name="item_discount_pct[]" class="form-control form-control-modern text-center calc-item disc_pct" value="0.00"></td>
                            <td><input type="number" step="any" name="item_tax_rate[]" class="form-control form-control-modern text-center calc-item tax_rate" value="<?= $default_tax_rate ?>"><?php if($fiscal_on) echo $fiscal_select(''); ?></td>
                            <td><input type="number" step="any" name="item_amount[]" class="form-control form-control-modern text-right amount bg-light font-weight-bold" value="0.00" readonly></td>
                            <td class="text-center align-middle"><button type="button" class="btn btn-xs btn-outline-danger remove_row"><i class="fas fa-trash"></i></button></td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Table Actions & File Upload -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
                <div class="d-flex align-items-center gap-2 mb-2 mb-sm-0">
                    <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold mr-2" id="add_item_row">
                        <i class="fas fa-plus mr-1"></i> Add Row
                    </button>
                    <label class="btn btn-sm btn-outline-secondary font-weight-bold mb-0 cursor-pointer">
                        <i class="fas fa-paperclip mr-1"></i> Attach Files
                        <input type="file" name="invoice_file" class="d-none" id="invoice_file_input" onchange="$('#file_name_display').text(this.files[0] ? this.files[0].name : '')">
                    </label>
                    <span class="text-muted text-xs ml-2" id="file_name_display"></span>
                </div>
            </div>

            <!-- Lower Section: Notes & Totals Breakdown -->
            <div class="row pt-3 border-top">
                <div class="col-md-6 form-group">
                    <label for="notes" class="form-label-custom">Payment Terms & Notes</label>
                    <textarea name="notes" id="notes" rows="4" class="form-control form-control-modern" placeholder="Payment terms, bank details, or notes..."><?php echo isset($notes) ? htmlspecialchars($notes) : "Payment due within 30 days."; ?></textarea>
                </div>

                <div class="col-md-6">
                    <div class="totals-card">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="font-weight-bold text-muted">Subtotal:</span>
                            <input type="number" step="any" name="subtotal" id="subtotal" class="form-control form-control-sm text-right bg-transparent border-0 font-weight-bold" style="width: 150px;" value="<?php echo isset($subtotal) ? $subtotal : '0.00'; ?>" readonly>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="font-weight-bold text-muted" id="tax_total_label">Total Tax (VAT <?= $default_tax_pct ?>):</span>
                            <input type="number" step="any" name="tax_amount" id="tax_amount" class="form-control form-control-sm text-right bg-transparent border-0 font-weight-bold" style="width: 150px;" value="<?php echo isset($tax_amount) ? $tax_amount : '0.00'; ?>" readonly>
                        </div>
                        <div class="d-flex justify-content-between mb-2 align-items-center">
                            <span class="font-weight-bold text-muted">Overall Discount:</span>
                            <input type="number" step="any" name="discount" id="discount" class="form-control form-control-modern text-right calc-totals" style="width: 150px;" value="<?php echo isset($discount) ? $discount : '0.00'; ?>">
                        </div>
                        <hr class="my-2">
                        <div class="d-flex justify-content-between align-items-center">
                            <h5 class="font-weight-bold text-navy m-0">Total<?php echo $_settings->currency_tag() ?>:</h5>
                            <input type="number" step="any" name="total" id="total" class="form-control form-control-lg text-right bg-transparent border-0 font-weight-bold text-success" style="width: 200px; font-size: 1.6rem;" value="<?php echo isset($total) ? $total : '0.00'; ?>" readonly>
                        </div>
                    </div>
                </div>
            </div>

            <?php echo \App\Services\ExtrafieldService::formBlock('invoice', isset($id) ? (int)$id : 0, $conn, $_settings); ?>

            <!-- Footer Save Actions Bar -->
            <div class="nv-save-bar">
                <a href="./?page=invoices" class="btn btn-sm btn-outline-secondary font-weight-bold px-4 nv-bar-back" aria-label="Back to Invoices List">
                    <i class="fas fa-arrow-left mr-1"></i> <span class="nv-bar-label">Back to Invoices List</span>
                </a>
                <?php if($nv_is_posted_edit): ?>
                <button type="submit" class="btn btn-primary bg-gradient-primary font-weight-bold px-4 shadow-sm">
                    <i class="fas fa-save mr-1"></i> Save Invoice
                </button>
                <?php else: ?>
                <span class="text-muted small mr-auto ml-3 d-none d-md-inline">A draft is not in the ledger and is not owed by the customer until you post it.</span>
                <button type="button" class="btn btn-outline-secondary font-weight-bold px-4 mr-2" id="btn_save_draft">
                    <i class="fas fa-save mr-1"></i> Save as Draft
                </button>
                <button type="button" class="btn btn-primary bg-gradient-primary font-weight-bold px-4 shadow-sm" id="btn_post_invoice">
                    <i class="fas fa-paper-plane mr-1"></i> Post Invoice
                </button>
                <?php if($nv_cash_sale): ?>
                <button type="button" class="btn btn-success font-weight-bold px-4 ml-2 shadow-sm" id="btn_cash_sale">
                    <i class="fas fa-cash-register mr-1"></i> Cash sale
                </button>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php if ($nv_cash_sale): ?>
<div class="modal fade" id="modal_cash_sale" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-navy text-white py-2">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-cash-register mr-1"></i> Cash sale</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <p class="h4 font-weight-bold text-center">Total<?php echo $_settings->currency_tag() ?>: <span id="cash_total"></span></p>
                <div id="cash_rows">
                    <div class="cash-row border rounded p-2 mb-2">
                        <div class="form-group mb-2">
                            <label class="form-label-custom">Paid by</label>
                            <select class="form-control form-control-modern cash-method" aria-label="Paid by">
                                <option value="cash">Cash</option>
                                <option value="card">Credit / Debit Card</option>
                                <option value="bank_transfer">Bank Transfer / Direct Deposit</option>
                                <option value="cheque">Cheque</option>
                                <option value="mobile_money">Mobile Money</option>
                            </select>
                        </div>
                        <div class="form-group mb-2">
                            <label class="form-label-custom">Into bank / cash account</label>
                            <select class="form-control form-control-modern cash-account" aria-label="Into bank / cash account">
                                <option value="">Default Cash Account</option>
                                <?php foreach ($accounts as $ac): if ($ac['type'] !== 'Bank') continue; ?>
                                <option value="<?php echo (int)$ac['id'] ?>"><?php echo htmlspecialchars($ac['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="d-flex align-items-end">
                            <div class="flex-fill">
                                <label class="form-label-custom">Amount</label>
                                <input type="number" step="0.01" min="0" class="form-control form-control-modern text-right cash-amount" aria-label="Amount">
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-danger ml-2 cash-remove d-none" title="Remove"><i class="fas fa-trash"></i></button>
                        </div>
                    </div>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <button type="button" class="btn btn-xs btn-link p-0 font-weight-bold" id="cash_add"><i class="fas fa-plus mr-1"></i> Add payment method</button>
                    <small class="text-muted" id="cash_left"></small>
                </div>
                <div class="form-row mb-2" id="cash_change_box">
                    <div class="col-7">
                        <label class="form-label-custom" for="cash_tendered">Cash received (optional)</label>
                        <input type="number" step="0.01" min="0" id="cash_tendered" class="form-control form-control-modern text-right">
                    </div>
                    <div class="col-5">
                        <span class="form-label-custom d-block">Change</span>
                        <span class="h5 font-weight-bold" id="cash_change">0.00</span>
                    </div>
                </div>
                <div class="form-group mb-2">
                    <label class="form-label-custom" for="cash_reference">Reference (optional)</label>
                    <input type="text" id="cash_reference" maxlength="100" class="form-control form-control-modern">
                </div>
                <small class="text-muted">This posts the invoice and records it as paid in full.</small>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-success font-weight-bold" id="btn_cash_confirm">Take payment &amp; print</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- MODAL 1: QUICK ADD CUSTOMER -->
<div class="modal fade" id="modal_quick_customer" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-navy text-white py-2">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-user-plus mr-1"></i> Quick Add New Customer</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="form_quick_customer">
                <div class="modal-body">
                    <div class="form-group mb-2">
                        <label class="form-label-custom">Customer Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control form-control-modern" placeholder="Company or Individual Name" required>
                    </div>
                    <div class="form-group mb-2">
                        <label class="form-label-custom">Customer Code</label>
                        <input type="text" name="party_code" class="form-control form-control-modern" placeholder="Automatic">
                    </div>
                    <div class="row">
                        <div class="col-6 form-group mb-2">
                            <label class="form-label-custom">Email</label>
                            <input type="email" name="email" class="form-control form-control-modern" placeholder="email@domain.com">
                        </div>
                        <div class="col-6 form-group mb-2">
                            <label class="form-label-custom">Phone</label>
                            <input type="text" name="phone" class="form-control form-control-modern" placeholder="+679 000 0000">
                        </div>
                    </div>
                    <div class="form-group mb-0">
                        <label class="form-label-custom">Address / City</label>
                        <input type="text" name="address" class="form-control form-control-modern" placeholder="Billing address">
                    </div>
                </div>
                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary font-weight-bold">Save & Select Customer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL 2: NEW ITEM MODAL (Matching User Attachment Screenshot 2) -->
<div class="modal fade" id="modal_quick_product" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content border-0 shadow-lg rounded-lg">
            <div class="modal-header border-bottom py-3">
                <h5 class="modal-title font-weight-bold text-dark m-0">New item</h5>
                <button type="button" class="close text-muted" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="form_quick_product">
                <input type="hidden" name="id" id="item_modal_id" value="">
                <input type="hidden" name="is_tracked" value="0"><input type="hidden" name="is_sold" value="0"><input type="hidden" name="is_purchased" value="0">
                <div class="modal-body p-4">
                    <div class="row mb-3">
                        <div class="col-md-5 form-group">
                            <label class="form-label-custom">Code <span class="text-muted">(required)</span></label>
                            <input type="text" name="product_code" id="item_modal_code" class="form-control form-control-modern" value="ITEM-<?php echo rand(100,999) ?>" required>
                        </div>
                        <div class="col-md-7 form-group">
                            <label class="form-label-custom">Name</label>
                            <input type="text" name="name" id="item_modal_name" class="form-control form-control-modern" placeholder="e.g. Consulting Fee / Product A" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label-custom" for="item_modal_barcode">Barcode (GTIN)</label>
                        <input type="text" name="barcode" id="item_modal_barcode" class="form-control form-control-modern" inputmode="numeric" maxlength="14" pattern="[0-9]{8,14}" placeholder="Optional: 8 to 14 digits, scan or type">
                    </div>

                    <!-- Checkboxes -->
                    <div class="form-group mb-3">
                        <div class="custom-control custom-checkbox mb-2">
                            <input type="checkbox" class="custom-control-input" id="item_is_tracked" name="is_tracked" value="1">
                            <label class="custom-control-label font-weight-bold text-dark" for="item_is_tracked">Track inventory item</label>
                        </div>
                        <small class="text-muted d-block ml-4">
                            Track the quantity and value of stock on hand. This option is suitable for organisations with less than 4,000 products or services.
                        </small>
                    </div>

                    <div class="form-group mb-3">
                        <div class="custom-control custom-checkbox mb-2">
                            <input type="checkbox" class="custom-control-input" id="item_is_purchased" name="is_purchased" value="1" checked>
                            <label class="custom-control-label font-weight-bold text-dark" for="item_is_purchased">Purchase</label>
                        </div>
                        <small class="text-muted d-block ml-4">Add item to bills, purchase orders, and other purchase transactions</small>
                    </div>

                    <div class="form-group mb-3">
                        <div class="custom-control custom-checkbox mb-2">
                            <input type="checkbox" class="custom-control-input" id="item_is_sold" name="is_sold" value="1" checked>
                            <label class="custom-control-label font-weight-bold text-dark" for="item_is_sold">Sell</label>
                        </div>
                        <small class="text-muted d-block ml-4 mb-2">Add item to invoices, quotes, and other sales transactions</small>

                        <div class="row ml-3 pt-2" id="sell_options_container">
                            <div class="col-md-4 form-group">
                                <label class="form-label-custom">Sale price<?php echo $_settings->currency_tag() ?></label>
                                <input type="number" step="any" name="selling_price" id="item_modal_price" class="form-control form-control-modern" value="0.00" required>
                            </div>
                            <div class="col-md-4 form-group">
                                <label class="form-label-custom">Sales account</label>
                                <select name="sales_account_id" id="item_modal_account" class="form-control form-control-modern">
                                    <?php $sales_account = (new \App\Services\AccountDefaultsService($conn, $_settings))->resolve('revenue'); // never the first by name ?>
                                    <?php if (!$sales_account): ?><option value="">Choose an account</option><?php endif; ?>
                                    <?php foreach($accounts as $ac): ?>
                                        <option value="<?php echo $ac['id'] ?>"<?php echo (int)$ac['id'] === $sales_account ? ' selected' : '' ?>><?php echo htmlspecialchars($ac['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label class="form-label-custom">Tax rate</label>
                                <select name="tax_rate_value" id="item_modal_tax" class="form-control form-control-modern">
                                    <?php foreach ((new \App\Services\TaxService($conn, $_settings))->codes('sale') as $tc): ?>
                                    <option value="<?= htmlspecialchars(number_format((float)$tc['rate'], 2, '.', '')) ?>"<?= (int)$tc['is_default'] ? ' selected' : '' ?>><?= htmlspecialchars($tc['name']) ?> (<?= rtrim(rtrim(number_format((float)$tc['rate'], 2), '0'), '.') ?>%)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-label-custom">Description</label>
                        <textarea name="description" id="item_modal_desc" rows="2" class="form-control form-control-modern" placeholder="Item description..."></textarea>
                    </div>
                </div>
                <div class="modal-footer border-top bg-light py-2 justify-content-between">
                    <button type="button" class="btn btn-sm btn-outline-secondary font-weight-bold" data-dismiss="modal">Cancel</button>
                    <div>
                        <button type="submit" class="btn btn-primary bg-gradient-primary font-weight-bold px-4 shadow-sm">Save</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL 3: MANAGE / EDIT ITEM LIST MODAL -->
<div class="modal fade" id="modal_manage_items" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content border-0 shadow-lg rounded-lg">
            <div class="modal-header border-bottom py-3 bg-light">
                <h5 class="modal-title font-weight-bold text-navy m-0"><i class="fas fa-boxes text-primary mr-2"></i> Manage / Edit Item List</h5>
                <button type="button" class="close text-muted" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-3" style="max-height: 450px; overflow-y: auto;">
                <table class="table table-hover table-striped table-bordered table-sm" id="manage_items_table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Item Name</th>
                            <th class="text-right">Sale Price</th>
                            <th>Description</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody id="manage_items_tbody">
                        <?php foreach($products as $pid => $pr): ?>
                        <tr id="item_row_<?php echo $pid ?>">
                            <td><b><?php echo htmlspecialchars($pr['product_code']) ?></b></td>
                            <td class="font-weight-bold text-navy"><?php echo htmlspecialchars($pr['name']) ?></td>
                            <td class="text-right text-success font-weight-bold">$<?php echo number_format($pr['selling_price'], 2) ?></td>
                            <td><small class="text-muted"><?php echo htmlspecialchars($pr['description'] ?: 'N/A') ?></small></td>
                            <td class="text-center">
                                <button type="button" class="btn btn-xs btn-primary edit_item_btn" data-id="<?php echo $pid ?>" data-code="<?php echo htmlspecialchars($pr['product_code']) ?>" data-name="<?php echo htmlspecialchars($pr['name']) ?>" data-price="<?php echo $pr['selling_price'] ?>" data-desc="<?php echo htmlspecialchars($pr['description']) ?>" data-barcode="<?php echo htmlspecialchars((string)($pr['barcode'] ?? '')) ?>"<?php echo \App\Support\ProductTax::attrs($fiscal_labels, $pr) ?>>
                                    <i class="fas fa-edit"></i> Edit
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="modal-footer border-top bg-light py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    $(function(){
        var base = <?php echo json_encode($fx_base) ?>;
        function sync_fx(){
            var c = $('#currency').val();
            var foreign = c && c !== base;
            $('#fx_rate_box').toggle(!!foreign);
            $('.fx-cur-name').text(c);
            if($('#currency').data('locked')){ $('#currency, #fx_rate').css('pointer-events','none').attr('tabindex','-1'); }
        }
        $('#currency').on('change', sync_fx);
        sync_fx();
    });
    function calculate_invoice_totals(){
        var subtotal = 0;
        var total_tax = 0;
        var tax_mode = $('#tax_type').val() || 'exclusive';

        $('#items-table tbody tr.item-row').each(function(){
            var qty = parseFloat($(this).find('.qty').val()) || 0;
            var price = parseFloat($(this).find('.price').val()) || 0;
            var disc_pct = parseFloat($(this).find('.disc_pct').val()) || 0;
            var tax_rate = (tax_mode === 'none') ? 0 : (parseFloat($(this).find('.tax_rate').val()) || 0);

            var line_raw = qty * price;
            var line_disc = line_raw * (disc_pct / 100);
            var line_sub = line_raw - line_disc;

            var line_tax = 0;
            if(tax_mode === 'exclusive'){
                line_tax = line_sub * (tax_rate / 100);
            } else if(tax_mode === 'inclusive'){
                line_tax = line_sub - (line_sub / (1 + (tax_rate / 100)));
            }

            var line_total = (tax_mode === 'exclusive') ? (line_sub + line_tax) : line_sub;

            $(this).find('.amount').val(line_total.toFixed(2));

            subtotal += line_sub;
            total_tax += line_tax;
        });

        var discount = parseFloat($('#discount').val()) || 0;
        var grand_total = (subtotal + (tax_mode === 'exclusive' ? total_tax : 0)) - discount;

        $('#subtotal').val(subtotal.toFixed(2));
        $('#tax_amount').val(total_tax.toFixed(2));
        $('#total').val(grand_total.toFixed(2));
        update_tax_labels();
    }

    // Name the rate in the tax labels only when every line has the same one.
    function update_tax_labels(){
        var rates = [];
        $('#items-table tbody tr.item-row .tax_rate').each(function(){
            var r = parseFloat($(this).val()) || 0;
            if($.inArray(r, rates) === -1) rates.push(r);
        });
        var one = rates.length === 1 ? rates[0] + '%' : '';
        $('#tax_type option[value="exclusive"]').text(one ? 'Tax exclusive (' + one + ' VAT added)' : 'Tax exclusive (tax added)');
        $('#tax_total_label').text(one && $('#tax_type').val() !== 'none' ? 'Total Tax (VAT ' + one + '):' : 'Total Tax:');
    }

    $(document).ready(function(){
        $('.select2').select2({
            placeholder: "Please select customer...",
            width: '100%'
        });

        // One combobox per line: search the product list, or type a name to
        // bill a custom item. A typed name posts a non-numeric product_id,
        // which save_invoice already stores as a custom line (product_id NULL).
        // The item_name input stays in the form, hidden and kept in sync.
        function init_item_select(){
            $('.product-select').each(function(){
                var sel = $(this), tr = sel.closest('tr');
                if(sel.hasClass('select2-hidden-accessible')) return;
                var name = tr.find('.item-name').val();
                if(name && !sel.val()){
                    // A saved custom line has a name but no product: show the name.
                    sel.append(new Option(name, 'custom:' + name, true, true));
                }
                tr.find('.item-name').addClass('d-none').prop('required', false);
                sel.select2({
                    width: '100%',
                    tags: true,
                    placeholder: 'Search items, or type a custom item...',
                    createTag: function(p){
                        var t = $.trim(p.term);
                        return t ? { id: 'custom:' + t, text: t, nv_custom: true } : null;
                    },
                    templateResult: function(d){
                        if(d.nv_custom){
                            return $('<span>').append($('<i class="fas fa-plus-circle mr-1 text-primary">'))
                                .append(document.createTextNode('Add "' + d.text + '" as a custom item'));
                        }
                        return d.text;
                    }
                });
            });
        }
        init_item_select();

        // Toggle Product Selection
        var active_row_for_new_item = null;

        $(document).on('change', '.product-select', function(){
            var opt = $(this).find('option:selected');
            var tr = $(this).closest('tr');
            if(opt.val() === "__new_item__"){
                active_row_for_new_item = tr;
                $('#form_quick_product')[0].reset();
                $('#item_modal_id').val('');
                $('#item_modal_code').val('ITEM-' + Math.floor(100 + Math.random() * 900));
                $('#modal_quick_product').modal('show');
            } else if(opt.val() !== ""){
                tr.find('.item-name').val(opt.text().trim());
                if(opt.data('price')) tr.find('.price').val(opt.data('price'));
                if(opt.data('desc')) tr.find('input[name="item_desc[]"]').val(opt.data('desc'));
                if(opt.attr('data-tax-label')){ tr.find('.fiscal-label').val(opt.attr('data-tax-label')); tr.find('.tax_rate').val(opt.attr('data-tax-rate')); tr.data('productLabel', true); } else if(tr.data('productLabel')){ tr.find('.fiscal-label').val(''); tr.find('.tax_rate').val(tr.find('.tax_rate').prop('defaultValue')); tr.removeData('productLabel'); }
                calculate_invoice_totals();
            }
        });

        // Customer terms: due date follows the customer's payment terms (until the user sets one), and the credit limit is shown.
        function apply_customer_terms(fromCustomer){
            var opt = $('#party_id option:selected'), terms = opt.data('terms'), limit = opt.data('limit');
            $('#credit_hint').text(limit !== undefined && limit !== '' ? 'Credit limit: ' + parseFloat(limit).toFixed(2) : '');
            $('#credit_override_box').toggleClass('d-none', limit === undefined || limit === '');
            if(terms !== undefined && terms !== '' && $('#invoice_date').val() && (fromCustomer || !$('#due_date').data('manual'))){
                if(!$('#due_date').data('manual')){
                    var d = new Date($('#invoice_date').val() + 'T00:00:00');
                    d.setDate(d.getDate() + parseInt(terms, 10));
                    $('#due_date').val(d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2));
                }
            }
        }
        $('#due_date').on('input', function(){ $(this).data('manual', true); });
        $('#party_id').on('change', function(){ apply_customer_terms(true); });
        $('#invoice_date').on('change', function(){ apply_customer_terms(false); });
        $('#credit_hint').text($('#party_id option:selected').data('limit') ? 'Credit limit: ' + parseFloat($('#party_id option:selected').data('limit')).toFixed(2) : '');
        $('#credit_override_box').toggleClass('d-none', !$('#party_id option:selected').data('limit'));

        // Customer price lists: fill each product line with the price the customer's list gives for that quantity.
        // A price the user has typed is left alone; a line the list no longer prices goes back to the normal price.
        function apply_list_prices(){
            var party = $('#party_id').val();
            if(!party) return;
            var lines = {}, rows = {};
            $('#items-table tbody tr.item-row').each(function(i){
                var pid = $(this).find('.product-select').val();
                if(pid && /^\d+$/.test(pid) && !$(this).find('.price').data('manual')){
                    lines[i] = { product_id: pid, qty: parseFloat($(this).find('.qty').val()) || 1 };
                    rows[i] = $(this);
                }
            });
            if($.isEmptyObject(lines)) return;
            $.post(_base_url_ + 'classes/Master.php?f=lookup_prices', { party_id: party, lines: lines }, function(r){
                if(!r || r.status !== 'success') return;
                $.each(r.prices, function(i, price){
                    var tr = rows[i], inp = tr.find('.price');
                    if(price !== null){
                        inp.val(parseFloat(price).toFixed(2)).data('listed', true);
                    } else if(inp.data('listed')){
                        var d = tr.find('.product-select option:selected').data('price');
                        if(d !== undefined) inp.val(d);
                        inp.data('listed', false);
                    }
                });
                calculate_invoice_totals();
            }, 'json');
        }
        $(document).on('input', '#items-table .price', function(){ $(this).data('manual', true); });
        $(document).on('change', '.product-select', function(){ $(this).closest('tr').find('.price').data('manual', false); setTimeout(apply_list_prices, 0); });
        $(document).on('change', '#items-table .qty', apply_list_prices);
        $('#party_id').on('change', function(){ $('#items-table .price').data('manual', false); apply_list_prices(); });

        $('#btn_open_product_modal').click(function(){
            active_row_for_new_item = $('#items-table tbody tr.item-row').last();
            $('#form_quick_product')[0].reset();
            $('#item_modal_id').val('');
            $('#item_modal_code').val('ITEM-' + Math.floor(100 + Math.random() * 900));
            $('#modal_quick_product').modal('show');
        });

        $('#btn_open_manage_items').click(function(){
            $('#modal_manage_items').modal('show');
        });

        $(document).on('click', '.edit_item_btn', function(){
            var id = $(this).data('id');
            var code = $(this).data('code');
            var name = $(this).data('name');
            var price = $(this).data('price');
            var desc = $(this).data('desc');

            $('#item_modal_id').val(id);
            $('#item_modal_code').val(code);
            $('#item_modal_name').val(name);
            $('#item_modal_price').val(price);
            $('#item_modal_desc').val(desc);
            $('#item_modal_barcode').val($(this).attr('data-barcode') || '');

            $('#modal_manage_items').modal('hide');
            $('#modal_quick_product').modal('show');
        });

        // Add Row Button
        $('#add_item_row').click(function(){
            // A new row offers exactly what the first row offers now: "+ Create new item...", and items created since the page loaded.
            var first_select_options = $('.product-select').first().find('option').not('[value^="custom:"]').clone().removeAttr('selected');
            var row = `<tr class="item-row">
                <td>
                    <select name="product_id[]" class="form-control form-control-modern product-select mb-1"></select>
                    <input type="text" name="item_name[]" class="form-control form-control-modern item-name" placeholder="Item / Service Name" required>
                </td>
                <td><input type="text" name="item_desc[]" class="form-control form-control-modern" placeholder="Optional description"></td>
                <td><input type="number" step="any" name="item_qty[]" class="form-control form-control-modern text-center calc-item qty" value="1" required></td>
                <td><input type="number" step="any" name="item_price[]" class="form-control form-control-modern text-right calc-item price" value="0.00" required></td>
                <td><input type="number" step="any" name="item_discount_pct[]" class="form-control form-control-modern text-center calc-item disc_pct" value="0.00"></td>
                <td><input type="number" step="any" name="item_tax_rate[]" class="form-control form-control-modern text-center calc-item tax_rate" value="<?= $default_tax_rate ?>"><?php if($fiscal_on) echo $fiscal_select(''); ?></td>
                <td><input type="number" step="any" name="item_amount[]" class="form-control form-control-modern text-right amount bg-light font-weight-bold" value="0.00" readonly></td>
                <td class="text-center align-middle"><button type="button" class="btn btn-xs btn-outline-danger remove_row"><i class="fas fa-trash"></i></button></td>
            </tr>`;
            var $row = $(row);
            $row.find('.product-select').empty().append(first_select_options).val('');
            $('#items-table tbody').append($row);
            init_item_select();
            calculate_invoice_totals();
        });

        // Remove Row
        $(document).on('click', '.remove_row', function(){
            if($('#items-table tbody tr.item-row').length > 1){
                $(this).closest('tr').remove();
                calculate_invoice_totals();
            } else {
                alert_toast("Invoice must contain at least one line item.", 'warning');
            }
        });

        // Calculate Totals on Change
        $(document).on('input change', '.calc-item, .calc-totals, #tax_type', function(){
            calculate_invoice_totals();
        });

        calculate_invoice_totals();

        // Modal Triggers
        $('#btn_open_customer_modal').click(function(){
            $('#modal_quick_customer').modal('show');
        });
        $('#btn_open_product_modal').click(function(){
            $('#modal_quick_product').modal('show');
        });

        // Quick Customer AJAX
        $('#form_quick_customer').submit(function(e){
            e.preventDefault();
            start_loader();
            $.ajax({
                url: _base_url_ + "classes/Master.php?f=save_party",
                method: "POST",
                data: $(this).serialize(),
                dataType: "json",
                error: err => {
                    console.log(err);
                    alert_toast("An error occurred.", 'error');
                    end_loader();
                },
                success: function(resp){
                    end_loader();
                    if(resp.status == 'success'){
                        alert_toast("Customer added successfully.", 'success');
                        $('#modal_quick_customer').modal('hide');
                        // Select the new customer where we are: reloading would lose the invoice being typed.
                        var name = $.trim(resp.name) + (resp.party_code ? ' (' + resp.party_code + ')' : '');
                        $('#party_id').append(new Option(name, resp.id, true, true)).trigger('change');
                        $('#form_quick_customer')[0].reset();
                    } else {
                        alert_toast(resp.msg || "Failed to save customer.", 'error');
                    }
                }
            });
        });

        // Quick Product AJAX
        $('#form_quick_product').submit(function(e){
            e.preventDefault();
            start_loader();
            $.ajax({
                url: _base_url_ + "classes/Master.php?f=save_product",
                method: "POST",
                data: $(this).serialize(),
                dataType: "json",
                error: err => {
                    console.log(err);
                    alert_toast("An error occurred.", 'error');
                    end_loader();
                },
                success: function(resp){
                    end_loader();
                    if(resp.status == 'success'){
                        alert_toast(resp.msg || "Item saved successfully.", 'success');
                        $('#modal_quick_product').modal('hide');

                        var new_id = resp.id || '';
                        var new_name = $('#item_modal_name').val();
                        var new_price = parseFloat($('#item_modal_price').val() || 0).toFixed(2);
                        var new_desc = $('#item_modal_desc').val();
                        var new_code = $('#item_modal_code').val();
                        var new_barcode = $.trim($('#item_modal_barcode').val());

                        if (new_id) {
                            // Update or append to option in all selects
                            $('.product-select').each(function(){
                                var sel = $(this);
                                if (sel.find('option[value="' + new_id + '"]').length > 0) {
                                    var opt = sel.find('option[value="' + new_id + '"]');
                                    opt.text(new_name).attr('data-price', new_price).attr('data-desc', new_desc).attr('data-barcode', new_barcode);
                                } else {
                                    sel.append('<option value="' + new_id + '" data-price="' + new_price + '" data-desc="' + new_desc + '" data-code="' + new_code + '" data-barcode="' + new_barcode + '">' + new_name + '</option>');
                                }
                            });

                            if (active_row_for_new_item) {
                                var sel = active_row_for_new_item.find('.product-select');
                                sel.val(new_id).trigger('change.select2');
                                active_row_for_new_item.find('.item-name').val(new_name);
                                active_row_for_new_item.find('.price').val(new_price);
                                active_row_for_new_item.find('input[name="item_desc[]"]').val(new_desc);
                                calculate_invoice_totals();
                            }
                        }
                    } else {
                        alert_toast(resp.msg || "Failed to save product.", 'error');
                    }
                }
            });
        });

        // Split payment on the invoice: rows are sent only when it is chosen.
        function split_left(){
            var on = $('#fiscal_payment_type').val() === 'split';
            $('#split_box').toggleClass('d-none', !on).find('select, input').prop('disabled', !on);
            var paid = 0;
            $('#split_rows .split-amount').each(function(){ paid += Math.round((parseFloat(this.value) || 0) * 100); });
            var left = Math.round((parseFloat($('#total').val()) || 0) * 100) - paid;
            $('#split_left').text(on && left ? (left > 0 ? 'Still to pay: ' : 'Over by: ') + (Math.abs(left) / 100).toFixed(2) : '');
        }
        $('#split_add').on('click', function(){
            var row = $('#split_rows .split-row').first().clone();
            row.find('select').val('cash');
            row.find('input').val('');
            $('#split_rows').append(row);
            split_left();
        });
        $(document).on('click', '.split-remove', function(){
            if($('#split_rows .split-row').length > 2){ $(this).closest('.split-row').remove(); split_left(); }
        });
        $(document).on('input change', '#fiscal_payment_type, .split-amount, .calc-item, .calc-totals, #tax_type', split_left);
        $(document).on('click', '.remove_row', split_left);
        split_left();

        // Scan a barcode, or type a code or name: the same item again adds one to its quantity.
        function scan_find(term){
            var opts = $('#items-table .product-select').first().find('option').filter(function(){ return /^\d+$/.test(this.value); });
            var low = term.toLowerCase();
            var tests = [
                function(o){ return $(o).attr('data-barcode') === term; },
                function(o){ return ($(o).attr('data-code') || '').toLowerCase() === low; },
                function(o){ return $.trim($(o).text()).toLowerCase() === low; },
                function(o){ return $.trim($(o).text()).toLowerCase().indexOf(low) !== -1; }
            ];
            for(var i = 0; i < tests.length; i++){
                var hit = opts.filter(function(){ return tests[i](this); });
                if(hit.length) return hit.length === 1 ? hit.val() : null;
            }
            return '';
        }
        function scan_add(){
            var term = $.trim($('#nv_scan').val());
            if(!term) return;
            var id = scan_find(term);
            if(!id){
                alert_toast(id === null ? "More than one item matches. Type more of the name." : "No item matches " + $('<i>').text(term).html() + ".", 'warning');
                $('#nv_scan').trigger('focus').trigger('select');
                return;
            }
            var rows = $('#items-table tbody tr.item-row');
            var same = rows.filter(function(){ return $(this).find('.product-select').val() === id; }).first();
            if(same.length){
                var qty = same.find('.qty');
                qty.val((parseFloat(qty.val()) || 0) + 1).trigger('input').trigger('change');
            } else {
                var tr = rows.filter(function(){ return !$(this).find('.product-select').val() && !$.trim($(this).find('.item-name').val()); }).first();
                if(!tr.length){
                    $('#add_item_row').trigger('click');
                    tr = $('#items-table tbody tr.item-row').last();
                }
                tr.find('.product-select').val(id).trigger('change');
            }
            split_left();
            $('#nv_scan').val('').trigger('focus');
        }
        $('#nv_scan').on('keydown', function(e){ if(e.which === 13){ e.preventDefault(); scan_add(); } });
        $('#nv_scan_add').on('click', scan_add);

        // Save as draft, or post (after a confirmation). The form is submitted with the chosen status.
        var nvPosting = false;
        $('#btn_save_draft').on('click', function(){
            $('#inv_status').val('draft');
            nvPosting = false;
            $('#invoice-form').trigger('submit');
        });
        $('#btn_post_invoice').on('click', function(){
            nvConfirm("Post this invoice? It is recorded in the ledger (accounts receivable and revenue), stock is taken for any stock items, and the customer owes the amount. After posting it can no longer go back to a draft; it can only be cancelled.", function(){
                $('#inv_status').val('unpaid');
                nvPosting = true;
                $('#invoice-form').trigger('submit');
            });
        });

        <?php if ($nv_cash_sale): ?>
        // Cash sale. One token per page load: sending it twice cannot make two invoices.
        var cashToken = <?php echo json_encode(bin2hex(random_bytes(16))) ?>, cashBusy = false;
        $('#btn_walk_in').on('click', function(){
            var opt = $('#party_id option[data-walkin], #party_id option[value="walkin"]').first();
            if(!opt.length){
                // Created for the company when the first cash sale is made.
                opt = $(new Option(<?php echo json_encode(\App\Services\CashSaleService::WALK_IN) ?>, 'walkin'));
                $('#party_id').append(opt);
            }
            $('#party_id').val(opt.val()).trigger('change');
        });
        $('#btn_cash_sale').on('click', function(){
            var form = $('#invoice-form')[0];
            if(!$('#party_id').val()){ alert_toast("Choose a customer, or press Walk-in.", 'warning'); return; }
            if($('#items-table tbody tr.item-row').filter(function(){ return !$.trim($(this).find('.item-name').val()); }).length){
                alert_toast("Choose an item, or type a name, on every line.", 'warning'); return;
            }
            if(!form.reportValidity()) return;
            $('#cash_total').text($('#total').val());
            cash_reset();
            $('#modal_cash_sale').modal('show');
        });

        // Paid by several methods: the first row holds the whole total until another is added.
        function cents(v){ return Math.round((parseFloat(v) || 0) * 100); }
        function cash_left(){
            var paid = 0, cash = 0;
            $('#cash_rows .cash-row').each(function(){
                var c = cents($(this).find('.cash-amount').val());
                paid += c;
                if($(this).find('.cash-method').val() === 'cash') cash += c;
            });
            var left = cents($('#total').val()) - paid, several = $('#cash_rows .cash-row').length > 1;
            $('#cash_left').text(left ? (left > 0 ? 'Still to pay: ' : 'Over by: ') + (Math.abs(left) / 100).toFixed(2) : '');
            $('#cash_rows .cash-remove').toggleClass('d-none', !several);
            $('#cash_change_box').toggle(cash > 0);
            var given = cents($('#cash_tendered').val());
            $('#cash_change').text(given ? (given >= cash ? ((given - cash) / 100).toFixed(2) : 'short ' + ((cash - given) / 100).toFixed(2)) : '0.00');
            $('#btn_cash_confirm').prop('disabled', cashBusy || left !== 0);
        }
        function cash_reset(){
            $('#cash_rows .cash-row').slice(1).remove();
            $('#cash_rows .cash-amount').val($('#total').val());
            $('#cash_tendered').val('');
            cash_left();
        }
        $('#cash_add').on('click', function(){
            if($('#cash_rows .cash-row').length >= <?php echo \App\Support\SplitPayment::MAX_ROWS ?>) return;
            var row = $('#cash_rows .cash-row').first().clone();
            var paid = 0;
            $('#cash_rows .cash-amount').each(function(){ paid += cents(this.value); });
            var left = cents($('#total').val()) - paid;
            row.find('.cash-method').val('card');
            row.find('.cash-account').val('');
            row.find('.cash-amount').val(left > 0 ? (left / 100).toFixed(2) : '');
            $('#cash_rows').append(row);
            cash_left();
        });
        $(document).on('click', '.cash-remove', function(){ $(this).closest('.cash-row').remove(); cash_left(); });
        $(document).on('input change', '#cash_rows .cash-amount, #cash_rows .cash-method, #cash_tendered', cash_left);
        $('#item_modal_barcode').on('keydown', function(e){ if(e.which === 13){ e.preventDefault(); } });
        $('#btn_cash_confirm').on('click', function(){
            if(cashBusy) return;
            cashBusy = true;
            $('#btn_cash_confirm, #btn_cash_sale, #btn_post_invoice, #btn_save_draft').prop('disabled', true);
            $('#modal_cash_sale').modal('hide');
            var data = new FormData($('#invoice-form')[0]);
            data.set('cash_token', cashToken);
            $('#cash_rows .cash-row').each(function(){
                data.append('cash_methods[]', $(this).find('.cash-method').val());
                data.append('cash_accounts[]', $(this).find('.cash-account').val());
                data.append('cash_amounts[]', $(this).find('.cash-amount').val());
            });
            data.set('cash_reference', $('#cash_reference').val());
            var again = function(){
                cashBusy = false;
                $('#btn_cash_confirm, #btn_cash_sale, #btn_post_invoice, #btn_save_draft').prop('disabled', false);
                end_loader();
            };
            start_loader();
            $.ajax({
                url: _base_url_ + "classes/Master.php?f=cash_sale",
                data: data, cache: false, contentType: false, processData: false, method: 'POST', dataType: 'json',
                error: function(){
                    // The same token goes again, so pressing Cash sale once more shows what happened.
                    again();
                    alert_toast("No answer from the server. Press Cash sale again on this page to check; it will not be entered twice.", 'error');
                },
                success: function(resp){
                    var view = './?page=invoices/view&id=' + (resp && resp.invoice_id);
                    if(resp && resp.status == 'success' && resp.printable){
                        location.href = resp.print_url;
                    } else if(resp && (resp.status == 'success' || resp.status == 'partial')){
                        // Posted: the form stays locked and the message stays until it has been read.
                        end_loader();
                        window.alert(resp.msg);
                        location.href = view;
                    } else {
                        again();
                        alert_toast((resp && resp.msg) || "The sale could not be saved.", 'error');
                    }
                }
            });
        });
        <?php endif; ?>

        // Submit Invoice Form
        $('#invoice-form').submit(function(e){
            e.preventDefault();
            if($('#party_id').val() === 'walkin'){
                alert_toast("A walk-in sale is paid at once: use Cash sale.", 'warning');
                return;
            }
            if(!$('#inv_status').val() && $('#btn_post_invoice').length){
                return; // new invoices and drafts are saved with one of the two buttons
            }
            var missing = false;
            $('#items-table tbody tr.item-row').each(function(){
                if(!$.trim($(this).find('.item-name').val())){ missing = true; }
            });
            if(missing){
                alert_toast("Choose an item, or type a name, on every line.", 'warning');
                return;
            }
            start_loader();
            $.ajax({
                url: _base_url_ + "classes/Master.php?f=save_invoice",
                data: new FormData($(this)[0]),
                cache: false,
                contentType: false,
                processData: false,
                method: 'POST',
                type: 'POST',
                dataType: 'json',
                error: err => {
                    console.log(err);
                    alert_toast("An error occurred while saving invoice.", 'error');
                    end_loader();
                },
                success: function(resp){
                    if(typeof resp == 'object' && resp.status == 'success'){
                        alert_toast($('#inv_status').val() === 'draft' ? "Draft saved. It is not in the ledger until you post it." : (nvPosting ? "Invoice posted." : "Invoice saved successfully."), 'success');
                        setTimeout(function(){
                            location.href = './?page=invoices';
                        }, 1000);
                    } else {
                        alert_toast(resp.msg || "Failed to save invoice.", 'error');
                        end_loader();
                    }
                }
            });
        });
    });
</script>
