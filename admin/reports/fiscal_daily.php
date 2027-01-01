<?php
/** Fiscal daily report: what FRCS signed on a day or over a period. */
require_once __DIR__ . '/_kit.php';

use App\Services\FiscalReportService;

if (!\App\Support\Features::vms()) {
    echo '<div class="alert alert-warning">' . htmlspecialchars(\App\Support\Features::REFUSED) . '</div>';
    return;
}
$from = nvr_date($_GET['from'] ?? null, date('Y-m-d'));
$to = nvr_date($_GET['to'] ?? null, $from);
if ($to < $from) {
    [$from, $to] = [$to, $from];
}
$r = (new FiscalReportService($conn))->build((int)$_settings->active_tenant_id(), $from, $to);
$types = FiscalReportService::INVOICE_TYPES;
$txs = FiscalReportService::TRANSACTION_TYPES;
$money = static fn (float $v): string => number_format($v, 2);
$e = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$period = $from === $to ? nvr_nice_date($from) : nvr_nice_date($from) . ' to ' . nvr_nice_date($to);

nvr_header([
    'page' => 'reports/fiscal_daily',
    'title' => 'Fiscal Daily Report',
    'icon' => 'fas fa-calendar-day',
    'from' => $from,
    'to' => $to,
    'subtitle' => $period . ($r['environment'] === 'sandbox' ? ' - SANDBOX (test documents)' : ''),
]);
?>
<h5>Totals (Normal and Advance only)</h5>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>Total</th><th class="num">Amount</th></tr></thead>
    <tbody>
        <tr><td>Total sales</td><td class="num"><?= $money($r['sales']) ?></td></tr>
        <tr><td>Total refunds</td><td class="num"><?= $money($r['refunds']) ?></td></tr>
        <tr><td><b>Net (sales less refunds)</b></td><td class="num"><b><?= $money($r['sales'] - $r['refunds']) ?></b></td></tr>
    </tbody>
</table></div>

<h5 class="mt-4">Signed documents by type</h5>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>Invoice type</th><th class="num">Sale</th><th class="num">Refund</th><th class="num">Total</th></tr></thead>
    <tbody>
    <?php foreach ($types as $i => $name): ?>
        <tr><td><?= $e($name) ?></td><td class="num"><?= $r['counts'][$i][0] ?></td><td class="num"><?= $r['counts'][$i][1] ?></td><td class="num"><?= array_sum($r['counts'][$i]) ?></td></tr>
    <?php endforeach; ?>
        <tr><td><b>All</b></td><td class="num"><b><?= array_sum(array_column($r['counts'], 0)) ?></b></td><td class="num"><b><?= array_sum(array_column($r['counts'], 1)) ?></b></td><td class="num"><b><?= count($r['documents']) ?></b></td></tr>
    </tbody>
</table></div>

<h5 class="mt-4">By payment type (Normal and Advance)</h5>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>Payment type</th><th class="num">Sales</th><th class="num">Refunds</th><th class="num">Net</th></tr></thead>
    <tbody>
    <?php foreach (FiscalReportService::PAYMENT_TYPES as $k => $name): $p = $r['payments'][$k] ?? ['sale' => 0.0, 'refund' => 0.0]; ?>
        <tr><td><?= $e($name) ?></td><td class="num"><?= $money($p['sale']) ?></td><td class="num"><?= $money($p['refund']) ?></td><td class="num"><?= $money($p['sale'] - $p['refund']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div>

<h5 class="mt-4">By tax label (Normal and Advance)</h5>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>Label</th><th>Tax</th><th class="num">Rate %</th><th class="num">Sales (tax incl.)</th><th class="num">Tax on sales</th><th class="num">Refunds (tax incl.)</th><th class="num">Tax on refunds</th><th class="num">Net tax</th></tr></thead>
    <tbody>
    <?php foreach ($r['taxes'] as $t): ?>
        <tr><td><?= $e($t['label']) ?></td><td><?= $e($t['name']) ?></td><td class="num"><?= $t['rate'] === null ? '' : $money($t['rate']) ?></td>
            <td class="num"><?= $money($t['sale']) ?></td><td class="num"><?= $money($t['sale_tax']) ?></td><td class="num"><?= $money($t['refund']) ?></td><td class="num"><?= $money($t['refund_tax']) ?></td><td class="num"><?= $money($t['sale_tax'] - $t['refund_tax']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$r['taxes']): ?><tr><td colspan="8">No sales or refunds in this period.</td></tr><?php endif; ?>
    </tbody>
</table></div>
<?php if ($r['no_tax_detail']): ?>
    <p class="text-danger text-sm"><?= (int)$r['no_tax_detail'] ?> document(s) came back from FRCS without a tax breakdown, so their tax is not in the tax columns above.</p>
<?php endif; ?>

<h5 class="mt-4">Documents without an FRCS signature (<?= count($r['missing']) ?>)</h5>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>Raised</th><th>Document</th><th>Type</th><th class="num">Amount</th><th>State</th><th>Why</th></tr></thead>
    <tbody>
    <?php foreach ($r['missing'] as $m): ?>
        <tr><td><?= $e($m['raised']) ?></td><td><?= $e($m['document']) ?></td><td><?= $e($types[$m['invoice_type']] . ' ' . $txs[$m['transaction_type']]) ?></td>
            <td class="num"><?= $m['amount'] === null ? '' : $money($m['amount']) ?></td><td><?= $e($m['state']) ?></td><td><?= $e($m['why']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$r['missing']): ?><tr><td colspan="6">None.</td></tr><?php endif; ?>
    </tbody>
</table></div>

<?php $q = mb_substr(trim((string)(is_string($_GET['q'] ?? null) ? $_GET['q'] : '')), 0, 60); $listed = FiscalReportService::matching($r['documents'], $q); ?>
<h5 class="mt-4">Signed documents (<?= count($listed) ?><?= $q !== '' ? ' of ' . count($r['documents']) : '' ?>)</h5>
<form class="form-inline mb-2 d-print-none" method="get" action="./">
    <input type="hidden" name="page" value="reports/fiscal_daily">
    <input type="hidden" name="from" value="<?= $e($from) ?>">
    <input type="hidden" name="to" value="<?= $e($to) ?>">
    <input type="search" name="q" class="form-control form-control-sm mr-2" maxlength="60" value="<?= $e($q) ?>" placeholder="SDC number, invoice or receipt number" aria-label="Search signed documents">
    <button type="submit" class="btn btn-sm btn-default"><i class="fas fa-search"></i> Search</button>
    <small class="text-muted ml-2">Searches the dates chosen above.</small>
</form>
<div class="nvr-scroll"><table class="nvr-table">
    <thead><tr><th>FRCS time</th><th>SDC invoice number</th><th>Type</th><th>Document</th><th>Reference</th><th>Payment</th><th class="num">Total</th></tr></thead>
    <tbody>
    <?php foreach ($listed as $d): ?>
        <tr><td><?= $e($d['time']) ?></td><td><?= $e($d['number']) ?></td><td><?= $e($types[$d['invoice_type']] . ' ' . $txs[$d['transaction_type']]) ?></td>
            <td><?= $e($d['document']) ?></td><td><?= $e($d['reference']) ?></td><td><?= $e($d['payments']) ?></td><td class="num"><?= $money($d['total']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$listed): ?><tr><td colspan="7">None.</td></tr><?php endif; ?>
    </tbody>
</table></div>
<?php
$notes = ['Figures come from the documents as signed by FRCS, by the date FRCS signed them (Fiji time). Copy, pro forma and training documents are counted but not added to any total.',
    'Documents without a signature are listed by the date they were raised and are not in the totals.'];
if ($r['external']) {
    $notes[] = (int)$r['external'] . ' sale(s) signed by another system in this period are not included.';
}
if ($r['other_environment']) {
    $notes[] = (int)$r['other_environment'] . ' document(s) signed in the other FRCS environment are not included.';
}
nvr_footer($notes, false);
