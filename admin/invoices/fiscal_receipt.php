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
    AND ((invoice_type IN ('proforma','training') AND source_type IN ('sales_order','training')) OR (invoice_type = 'advance' AND source_type = 'advance'))");
$doc = $q ? $q->fetch_assoc() : null;
if (!\App\Support\Features::vms() || !$doc) {
    http_response_code(404);
    die('Receipt not found.');
}
if (!$_settings->can_access($doc['source_type'] === 'training' ? 'invoices_view' : 'sales_orders_view')) {
    http_response_code(403);
    die('You do not have permission to view this receipt.');
}
header('Cache-Control: private, no-store, max-age=0');
$orderId = $doc['source_type'] === 'sales_order' ? (int)$doc['source_id'] : 0;
$claimed = false;
// An advance receipt is a fiscal original: it is given once, and after that as a signed copy.
if ($doc['source_type'] === 'advance') {
    $orderId = (int)(\App\Services\AdvanceService::one($conn, $tenant, (int)$doc['source_id'])['order_id'] ?? 0);
    $fiscal = new \App\Services\FiscalisationService($conn, (int)$_settings->userdata('id'));
    $printable = $fiscal->printable($tenant, $doc);
    if (!$printable['doc']) {
        die('The original has already been issued, and FRCS has not signed the copy yet. Try again shortly.');
    }
    $doc = $printable['doc'];
    $id = (int)$doc['id'];
}

// In the company's own invoice format; the plain FRCS text below only when it cannot be laid out.
if (($parts = \App\Support\FiscalJournal::of($doc)) !== null) {
    $brand = \App\Support\TenantDocFormat::letterhead($conn, $tenant);
    $tmpl = \App\Support\TenantDocFormat::template($conn, $tenant);
    $extra = ['notes' => ['' => (string)($tmpl['footer_notes'] ?? '')]];
    if ($orderId) {
        $o = $conn->query("SELECT s.order_no, s.order_date, p.name, p.address FROM sales_order_list s LEFT JOIN party_list p ON p.id = s.party_id AND p.tenant_id = s.tenant_id
            WHERE s.id = {$orderId} AND s.tenant_id = {$tenant}");
        if ($o && ($so = $o->fetch_assoc())) {
            $extra['refs'] = ['Order no.' => (string)$so['order_no'], 'Date' => date('d M Y', strtotime((string)$so['order_date']))];
            $extra['customer'] = ['name' => (string)$so['name'], 'address' => (string)$so['address']];
        }
    }
    $pdf = new \App\Support\PdfDoc('P', 'mm', 'A4');
    $tp = \App\Support\PdfTemplate::from($tmpl);
    $pdf->bodyFont = $tp->font;
    $pdf->pageBg = $tp->bg;
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 20);
    $pdf->AliasNbPages('{nb}');
    $pdf->footerText = \App\Support\PdfDoc::t((string)$brand['name'] . ' - ' . ucfirst($doc['invoice_type']) . ' ' . $doc['transaction_type']);
    \App\Support\FiscalInvoicePdf::draw($pdf, $tp, $brand, $doc, $parts, $extra);
    $data = $pdf->Output('S');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . ucfirst($doc['invoice_type']) . '-' . $id . '.pdf"');
    header('Content-Length: ' . strlen($data));
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}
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
