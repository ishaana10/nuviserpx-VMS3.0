<?php
// Downloading or emailing a signed invoice gives the original again and sends nothing to FRCS; paper prints give the copy.
require __DIR__ . '/_vms.php';
[$c, $fake, $inv] = vms_world();
$fs = new \App\Services\FiscalisationService($c);
$kinds = static fn (int $id, bool $electronic): array => array_column($fs->printSet(1, $id, $electronic)['docs'], 'invoice_type');
$copies = static fn (int $id): int => (int)$c->query("SELECT COUNT(*) FROM fiscal_documents WHERE source_type='invoice' AND source_id=$id AND invoice_type='copy'")->fetch_row()[0];

$id = (int)vms_invoice($inv, [['Widget', 1, 10, 15]])['id'];
$n = $fake->signCount;
check('the first download is the original', $kinds($id, true) === ['normal']);
check('a second download is still the original', $kinds($id, true) === ['normal'] && $inv->pdf($id, true) !== null && $inv->pdfForPortal($id, 1, 1, true) !== null);
check('and nothing more is sent to FRCS', $fake->signCount === $n && $copies($id) === 0);
check('a print after that is the copy', $kinds($id, false) === ['copy'] && $copies($id) === 1);
check('a download after the print is still the original', $kinds($id, true) === ['normal'] && $copies($id) === 1);

$id2 = (int)vms_invoice($inv, [['Widget', 1, 10, 15]])['id'];
check('printed first', $inv->pdf($id2) !== null);
$fake->mode = 'down';
$calls = count($fake->calls);
check('the original can be downloaded while FRCS is unreachable', $kinds($id2, true) === ['normal'] && $inv->pdf($id2, true) !== null && count($fake->calls) === $calls);
$fake->mode = 'ok';

$id3 = (int)vms_invoice($inv, [['Widget', 1, 10, 15]])['id'];
$inv->pdf($id3, true);
$inv->emailInvoice($id3);   // no SMTP here: the send fails
check('a failed resend leaves the issued original issued', (int)$c->query("SELECT COUNT(*) FROM fiscal_documents WHERE source_type='invoice' AND source_id=$id3 AND issued_at IS NOT NULL")->fetch_row()[0] === 1);

$root = dirname(__DIR__, 2);
$src = static fn (string $f): string => (string)file_get_contents("$root/$f");
check('emailing an invoice asks for the electronic original', str_contains($src('src/Services/InvoiceService.php'), '$this->pdf($id, true)'));
check('the Download buttons ask for it, viewing and printing do not', str_contains($src('admin/invoices/invoice_pdf.php'), "isset(\$_GET['download'])") && preg_match('/->pdf\(.*isset\(\$_GET\[\'download\'\]\)\)/', $src('admin/invoices/invoice_pdf.php')) === 1
    && preg_match('/->pdfForPortal\(.*isset\(\$_GET\[\'download\'\]\)\)/', $src('portal/invoice_pdf.php')) === 1);
