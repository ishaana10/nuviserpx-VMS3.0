<?php
/**
 * One signed pro forma or training receipt for printing. ?id=N (fiscal record). Both carry "THIS IS NOT A FISCAL
 * INVOICE", so they may be printed again. Normal sales and refunds are never served here: see invoice_pdf.php.
 */
require_once(__DIR__ . '/../../config.php');

if (!$_settings->userdata('id')) {
    http_response_code(401);
    die('Sign in to view this receipt.');
}
$tenant = (int)$_settings->active_tenant_id();
$id = (int)($_GET['id'] ?? 0);
$q = $conn->query("SELECT * FROM fiscal_documents WHERE id = {$id} AND tenant_id = {$tenant} AND status = 'signed'
    AND invoice_type IN ('proforma','training') AND source_type IN ('sales_order','training')");
$doc = $q ? $q->fetch_assoc() : null;
if (!\App\Support\Features::vms() || !$doc) {
    http_response_code(404);
    die('Receipt not found.');
}
if (!$_settings->can_access($doc['source_type'] === 'sales_order' ? 'sales_orders_view' : 'invoices_view')) {
    http_response_code(403);
    die('You do not have permission to view this receipt.');
}
header('Cache-Control: private, no-store, max-age=0');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars(ucfirst($doc['invoice_type']) . ' ' . $doc['transaction_type']) ?></title>
    <style>
        body { margin: 0; padding: 12px; background: #fff; color: #000; font-family: Arial, sans-serif; text-align: center; }
        .bar { margin-bottom: 12px; }
        .bar button { padding: 8px 14px; border: 1px solid #64748b; border-radius: 4px; background: #fff; cursor: pointer; }
        .nv-fiscal-receipt { min-width: 0 !important; width: 72mm; border: 0 !important; margin: 0 auto !important; padding: 0 !important; }
        .nv-fiscal-receipt pre { font-size: 11px !important; }
        @page { margin: 3mm; }
        @media print { body { padding: 0; } .bar, .small { display: none !important; } }
    </style>
</head>
<body>
    <div class="bar"><button type="button" onclick="window.print()">Print</button></div>
    <?= \App\Support\FiscalReceipt::html($doc) ?>
</body>
</html>
