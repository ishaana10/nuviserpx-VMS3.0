<?php
/**
 * The page a cash sale prints: the FRCS receipt alone, for an 80mm roll or A4. ?id=N (invoice id)
 * A company without fiscal signing gets the normal invoice. Nothing is printed while FRCS has not signed.
 */
require_once(__DIR__ . '/../../config.php');

if (!$_settings->userdata('id')) {
    http_response_code(401);
    die('Sign in to view this receipt.');
}
if (!$_settings->can_access('invoices_view')) {
    http_response_code(403);
    die('You do not have permission to view invoices.');
}
$tenant = (int)$_settings->active_tenant_id();
$id = (int)($_GET['id'] ?? 0);
$q = $conn->query("SELECT invoice_no, status FROM invoice_list WHERE id = {$id} AND tenant_id = {$tenant}");
$invoice = $q ? $q->fetch_assoc() : null;
if (!$invoice) {
    http_response_code(404);
    die('Invoice not found.');
}

$fiscal = new \App\Services\FiscalisationService($conn);
$sale = null;
foreach ($fiscal->documents($tenant, 'invoice', $id) as $d) {
    if ($d['status'] === 'signed' && $d['invoice_type'] === 'normal' && $d['transaction_type'] === 'sale') {
        $sale = $d;
    }
}
$hold = $sale === null ? $fiscal->outputProblem($tenant, 'invoice', $id) : null;
if ($sale === null && $hold === null) {
    header('Location: invoice_pdf.php?id=' . $id);
    exit;
}
if ($sale === null) {
    http_response_code(409);
}
// The original prints once; reloading or coming back later gives the signed copy.
if ($sale !== null) {
    $sale = $fiscal->printable($tenant, $sale)['doc'];
    if ($sale === null) {
        $hold = 'The original receipt has already been issued, and FRCS has not signed the copy yet. Try again shortly.';
        http_response_code(409);
    }
}
header('Cache-Control: private, no-store, max-age=0');
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt <?= $e((string)$invoice['invoice_no']) ?></title>
    <style>
        body { margin: 0; padding: 12px; background: #fff; color: #000; font-family: Arial, sans-serif; text-align: center; }
        .bar { margin-bottom: 12px; }
        .bar a, .bar button { display: inline-block; margin: 0 4px; padding: 8px 14px; border: 1px solid #64748b; border-radius: 4px; background: #fff; color: #000; font-size: 14px; text-decoration: none; cursor: pointer; }
        /* Narrow enough for a 72mm printable width; the same column sits in the middle of an A4 page. */
        .nv-fiscal-receipt { min-width: 0 !important; width: 72mm; border: 0 !important; margin: 0 auto !important; padding: 0 !important; }
        .nv-fiscal-receipt pre { font-size: 11px !important; }
        @page { margin: 3mm; }
        @media print { body { padding: 0; } .bar, .small { display: none !important; } }
    </style>
</head>
<body>
    <div class="bar">
        <?php if ($sale !== null): ?><button type="button" onclick="window.print()">Print</button><?php endif; ?>
        <a href="../?page=invoices/manage_invoice">New sale</a>
        <a href="../?page=invoices/view&amp;id=<?= $id ?>">Open invoice</a>
    </div>
    <?php if ($sale !== null): ?>
        <?php // The company's own logo above, and its footer note below, the FRCS receipt.
        $brand = \App\Support\TenantDocFormat::letterhead($conn, $tenant);
        $footer = trim(\App\Support\TenantDocFormat::template($conn, $tenant)['footer_notes']); ?>
        <?php if ($brand['logo'] !== '' && is_file(base_app . explode('?', $brand['logo'])[0])): ?>
            <div><img src="<?= $e(validate_image($brand['logo'])) ?>" alt="<?= $e($brand['name']) ?>" style="max-width:60mm;max-height:22mm;margin-bottom:4px"></div>
        <?php endif; ?>
        <?= \App\Support\FiscalReceipt::html($sale) ?>
        <?php if ($footer !== ''): ?><div style="width:72mm;margin:6px auto;font-size:11px;white-space:pre-line"><?= $e($footer) ?></div><?php endif; ?>
        <script>window.addEventListener('load', function () { window.print(); });</script>
    <?php else: ?>
        <p><?= $e((string)$hold) ?></p>
    <?php endif; ?>
</body>
</html>
