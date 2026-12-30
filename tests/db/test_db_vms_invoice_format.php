<?php
// A signed sale prints as the company's own invoice with the FRCS details built in: no separate slip.
require __DIR__ . '/_vms.php';
[$c, $fake, $inv] = vms_world();

$journal = static function (string $type, string $sdc, bool $copy = false, string $extra = ''): string {
    preg_match("/\\\$sale = <<<J\n(.*?)\nJ;/s", file_get_contents(dirname(__DIR__) . '/test_fiscal_journal.php'), $m);
    $j = str_replace(['NORMAL SALE', '45KNFVDE-B3M3WRO0-19', "SDC Time:"], [$type, $sdc, $extra . 'SDC Time:'], $m[1]);
    return $copy ? str_replace("Label        Name", "THIS IS NOT A FISCAL INVOICE\nLabel        Name", $j) : $j;
};
$text = static function (string $pdf): string {
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
    return $pdf . implode('', array_map(static fn ($s) => (string)@gzuncompress($s), $m[1]));
};
$pages = static fn (string $pdf): int => preg_match_all('#/Type /Page\b(?!s)#', $pdf);
$sign = static function (int $id, string $invoiceType, string $j) use ($c): void {
    $json = $c->real_escape_string((string)json_encode(['journal' => $j]));
    $c->query("UPDATE fiscal_documents SET response_json = '$json' WHERE source_type = 'invoice' AND source_id = $id AND invoice_type = '$invoiceType'");
};

$c->query("INSERT INTO invoice_templates (tenant_id, template_name, label_color, font_color, font_family, bg_color, footer_notes) VALUES (1,'continental','#aa0000','#00aa00','serif','#eeeeee','Format footer note')");
$t = \App\Support\TenantDocFormat::template($c, 1);
check('every template setting reaches the PDF', $t['template_name'] === 'continental' && $t['font_family'] === 'serif' && $t['font_color'] === '#00aa00' && $t['bg_color'] === '#eeeeee');

$id = (int)vms_invoice($inv, [['TEST Barcode Item', 1, 100, 15]])['id'];
$sign($id, 'normal', $journal('NORMAL SALE', 'SDC-LAYOUT-1'));
$out = $text($inv->pdf($id)['data'] ?? '');
check('one page: the invoice is the fiscal invoice', $pages($out) === 1);
check('it carries the signed values', str_contains($out, 'SDC-LAYOUT-1') && str_contains($out, 'FISCAL INVOICE  -  NORMAL SALE') && str_contains($out, 'TEST Barcode Item') && str_contains($out, 'END OF FISCAL INVOICE'));
check('in the company font, colour and footer', str_contains($out, 'Times-Roman') && str_contains($out, '0.667 0.000 0.000 rg') && str_contains($out, 'Format footer note'));

$inv->pdf($id);                                                  // signs the copy
$sign($id, 'copy', $journal('COPY SALE', 'SDC-LAYOUT-2', true));
$out = $text($inv->pdf($id)['data'] ?? '');
check('the reprint is the copy, with its warning', str_contains($out, 'SDC-LAYOUT-2') && str_contains($out, 'THIS IS NOT A FISCAL INVOICE') && !str_contains($out, 'SDC-LAYOUT-1 '));

$sign($id, 'copy', $journal('COPY SALE', 'SDC-LAYOUT-3', true, "Something FRCS added\n"));
$out = $text($inv->pdf($id)['data'] ?? '');
check('text that has no place in the layout is printed whole', str_contains($out, 'Something FRCS added') && $pages($out) === 2);
// A very long sale: every signed figure stays on the page of its item, and nothing runs over the totals.
$parts = \App\Support\FiscalJournal::parse($journal('NORMAL SALE', 'SDC-LONG'));
$parts['items'] = [];
for ($n = 1; $n <= 24; $n++) {
    $parts['items'][] = ['name' => "Item$n", 'label' => 'D', 'price' => '80.50', 'qty' => '1', 'total' => sprintf('%d.77', 1000 + $n)];
}
$pdf = new \App\Support\PdfDoc('P', 'mm', 'A4');
$pdf->SetMargins(15, 15, 15);
$pdf->SetAutoPageBreak(true, 20);
\App\Support\FiscalInvoicePdf::draw($pdf, \App\Support\PdfTemplate::from([]), ['name' => 'Co', 'logo' => '', 'address' => '', 'email' => '', 'phone' => '', 'tin' => ''],
    ['invoice_type' => 'proforma', 'transaction_type' => 'refund', 'response_json' => '{}'], $parts, ['descriptions' => array_fill(0, 24, str_repeat('long words ', 27))]);
$raw = $pdf->Output('S');
preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m);
$together = 0;
foreach ($m[1] as $stream) {
    $page = (string)@gzuncompress($stream);
    for ($n = 1; $n <= 24; $n++) {
        $together += (int)(str_contains($page, "(Item$n)") && str_contains($page, sprintf('(%d.77)', 1000 + $n)));
    }
}
check('long sale: each item keeps its figures on its own page', $together === 24 && $pages($raw) > 2);
check('a pro forma refund is not called a credit note', str_contains($text($raw), 'PRO FORMA INVOICE') && !str_contains($text($raw), 'CREDIT NOTE'));
nv_done();
