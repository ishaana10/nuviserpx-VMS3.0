<?php

declare(strict_types=1);

namespace App\Support;

/** One signed FRCS document drawn in the company's own invoice format (letterhead, colour, font, layout). */
final class FiscalInvoicePdf
{
    private const W = [86, 14, 24, 26, 30];   // item, label, qty, price, amount

    /** The document's name at the top. A copy of an advance receipt is still named as an advance. */
    public static function title(array $doc): string
    {
        $named = ['proforma' => 'PRO FORMA INVOICE', 'training' => 'TRAINING INVOICE'][$doc['invoice_type']] ?? null;
        if ($named) {
            return $named;
        }
        $refund = $doc['transaction_type'] === 'refund';
        if ($doc['invoice_type'] === 'advance' || ($doc['source_type'] ?? '') === 'advance') {
            return $refund ? 'ADVANCE REFUND' : 'ADVANCE INVOICE';
        }
        return $refund ? 'CREDIT NOTE' : 'TAX INVOICE';
    }

    /**
     * Adds the document to $pdf on a new page.
     *
     * @param array<string,mixed> $parts FiscalJournal::of($doc)
     * @param array<string,mixed> $extra refs (label => text), customer (party row), descriptions (per line),
     *                                   account (label => amount), notes (heading => text)
     */
    public static function draw(PdfDoc $pdf, PdfTemplate $tp, array $brand, array $doc, array $parts, array $extra = []): void
    {
        $t = [PdfDoc::class, 't'];
        $f = $tp->font;
        $tx = $tp->text;
        $lb = $tp->label;
        $compact = $tp->layout === 'compact';
        $row = $compact ? 4.4 : 5.2;
        $qrData = FiscalReceipt::parts($doc);

        $pdf->AddPage();
        $pdf->letterhead($brand);

        $color = static function (array $c) use ($pdf): void {
            $pdf->SetTextColor($c[0], $c[1], $c[2]);
        };
        $need = static function (float $h) use ($pdf): bool {
            if ($pdf->GetY() + $h <= $pdf->GetPageHeight() - 20) {
                return false;
            }
            $pdf->AddPage();
            return true;
        };
        $rule = static function (float $gap = 1.5) use ($pdf): void {
            $pdf->SetDrawColor(203, 213, 225);
            $y = $pdf->GetY() + $gap;
            $pdf->Line(15, $y, 195, $y);
            $pdf->SetY($y + $gap);
        };
        $warn = static function () use ($pdf, $f): void {
            // Twice the size of the total (11 pt).
            $pdf->SetFont($f, 'B', 22);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->Cell(0, 10, FiscalReceipt::WARNING, 0, 1, 'C');
        };

        // Title, with FRCS's begin marker and transaction type
        $pdf->Ln(3);
        $title = self::title($doc);
        $pdf->SetFont($f, 'B', 20);
        if ($tp->layout === 'continental') {
            $pdf->SetFillColor($lb[0], $lb[1], $lb[2]);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->Cell(0, 12, '  ' . $title, 0, 1, 'L', true);
        } else {
            $color($lb);
            $pdf->Cell(0, 10, $title, 0, 1);
        }
        $pdf->SetFont($f, 'B', 9);
        $color($tx);
        $pdf->Cell(0, 6, $t($parts['begin'] . '  -  ' . $parts['type']), 'TB', 1, 'C');
        if ($parts['warning'] || $qrData['warn']) {
            $pdf->Cell(0, 7, '', 0, 1);
            $pdf->SetY($pdf->GetY() - 6);
            $warn();
        }
        $pdf->Ln(2);

        // Left: the seller as registered with FRCS, then the signed invoice details. Right: the customer.
        $top = $pdf->GetY();
        $pdf->SetFont($f, 'B', 8.5);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(100, 4.5, 'SELLER (FRCS REGISTRATION)', 0, 1);
        $pdf->SetFont($f, '', 8.5);
        $color($tx);
        foreach ($parts['header'] as $i => $line) {
            $pdf->Cell(100, 4, $t(($i === 0 ? 'TIN: ' : '') . $line), 0, 1);
        }
        $pdf->Ln(1.5);
        foreach ($parts['meta'] as [$k, $v]) {
            $pdf->SetFont($f, 'B', 8.5);
            $pdf->Cell(30, 4.3, $t($k), 0, 0);
            $pdf->SetFont($f, '', 8.5);
            $pdf->MultiCell(75, 4.3, $t($v), 0, 'L');
        }
        $left = $pdf->GetY();
        $customer = $extra['customer'] ?? null;
        $right = $top;
        foreach ($extra['refs'] ?? [] as $k => $v) {
            $pdf->SetXY(125, $right);
            $pdf->SetFont($f, 'B', 9);
            $color($tx);
            $pdf->Cell(24, 4.6, $t((string)$k), 0, 0);
            $pdf->SetFont($f, '', 9);
            $pdf->Cell(46, 4.6, $t((string)$v), 0, 0);
            $right += 4.6;
        }
        if ($customer !== null) {
            $pdf->SetXY(125, $right > $top ? $right + 2 : $top);
            $pdf->SetFont($f, 'B', 8.5);
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(70, 4.5, 'BILL TO', 0, 2);
            $pdf->SetFont($f, 'B', 11);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->MultiCell(70, 5.2, $t((string)($customer['name'] ?? '')), 0, 'L');
            $pdf->SetFont($f, '', 8.5);
            $pdf->SetTextColor(90, 100, 115);
            foreach (array_slice(array_filter(array_map('trim', explode("\n", (string)($customer['address'] ?? '')))), 0, 4) as $line) {
                $pdf->SetX(125);
                $pdf->Cell(70, 4.2, $t($line), 0, 1);
            }
        }
        $pdf->SetY(max($left, $right, $customer !== null ? $pdf->GetY() : $left) + 4);

        // Items, exactly as signed (prices include tax)
        $grid = $tp->layout === 'spreadsheet';
        $head = static function () use ($pdf, $tp, $f, $lb, $tx, $grid): void {
            $pdf->SetFont($f, 'B', $tp->layout === 'compact' ? 8.5 : 9);
            $fill = true;
            if ($tp->layout === 'continental') {
                $pdf->SetFillColor($lb[0], $lb[1], $lb[2]);
                $pdf->SetTextColor(255, 255, 255);
            } elseif ($tp->layout === 'compact') {
                $pdf->SetFillColor(15, 23, 42);
                $pdf->SetTextColor(255, 255, 255);
            } elseif ($grid) {
                $pdf->SetFillColor(241, 245, 249);
                $pdf->SetTextColor($tx[0], $tx[1], $tx[2]);
                $pdf->SetDrawColor(203, 213, 225);
            } else {
                $fill = false;
                $pdf->SetTextColor($lb[0], $lb[1], $lb[2]);
                $pdf->SetDrawColor($lb[0], $lb[1], $lb[2]);
            }
            foreach (['Description', 'Label', 'Qty', 'Price', 'Amount'] as $i => $h) {
                $pdf->Cell(self::W[$i], 7, $h, $grid ? 1 : ($tp->layout === 'standard' ? 'B' : 0), 0, $i === 0 ? 'L' : 'R', $fill);
            }
            $pdf->Ln();
        };
        $need(20);
        $head();
        foreach ($parts['items'] as $n => $it) {
            // One line at a time, so a long name or description carries on to the next page without
            // pulling the signed figures away from the item: they stay on its first line.
            $lines = [];
            $pdf->SetFont($f, 'B', 9);
            foreach (self::wrap($pdf, $t($it['name']), self::W[0] - 3) as $l) {
                $lines[] = [$l, true];
            }
            if ((string)($it['gtin'] ?? '') !== '') {
                $pdf->SetFont($f, '', 8.5);
                $lines[] = [$t('GTIN: ' . $it['gtin']), false];
            }
            $desc = trim((string)($extra['descriptions'][$n] ?? ''));
            if ($desc !== '') {
                $pdf->SetFont($f, '', 8.5);
                foreach (self::wrap($pdf, $t(mb_substr($desc, 0, 300)), self::W[0] - 3) as $l) {
                    $lines[] = [$l, false];
                }
            }
            $top = null;
            $side = static function (float $from, float $to) use ($pdf, $grid): void {
                if ($grid) {
                    $pdf->SetDrawColor(203, 213, 225);
                    $x = 15;
                    foreach ([0, ...self::W] as $w) {
                        $x += $w;
                        $pdf->Line($x, $from, $x, $to);
                    }
                }
            };
            foreach ($lines as $i => [$text, $isName]) {
                $h = $isName ? $row : 4.3;
                // Keep at least the first three lines of an item together.
                $keep = $i === 0 ? $row * min(3, count($lines)) + 1 : $h + 1;
                if ($pdf->GetY() + $keep > $pdf->GetPageHeight() - 20) {
                    if ($top !== null) {
                        $side($top, $pdf->GetY());
                    }
                    $pdf->AddPage();
                    $head();
                    $top = null;
                }
                $y = $pdf->GetY();
                $top ??= $y;
                $pdf->SetFont($f, $isName ? 'B' : '', $isName ? 9 : 8.5);
                if ($isName) {
                    $color($tx);
                } else {
                    $pdf->SetTextColor(100, 116, 139);
                }
                $pdf->Cell(self::W[0], $h, $text, 0, 0);
                if ($i === 0) {
                    $pdf->SetFont($f, '', 9);
                    $color($tx);
                    foreach (['label', 'qty', 'price', 'total'] as $c => $k) {
                        $pdf->Cell(self::W[$c + 1], $h, $t($it[$k]), 0, 0, 'R');
                    }
                }
                $pdf->SetXY(15, $y + $h);
            }
            $end = $pdf->GetY() + 1;
            $pdf->SetDrawColor($grid ? 203 : 226, $grid ? 213 : 232, $grid ? 225 : 240);
            $pdf->Line(15, $end, 195, $end);
            $side($top, $end);
            $pdf->SetY($end + 0.8);
        }

        // Totals and payments
        $need(8 + 6 * count($parts['totals']));
        $pdf->Ln(1);
        foreach ($parts['totals'] as $i => [$k, $v]) {
            $bold = $i === 0;
            $pdf->SetFont($f, $bold ? 'B' : '', $bold ? 11 : 9.5);
            $color($bold ? $lb : $tx);
            $pdf->Cell(150, $bold ? 7 : 5.2, $t($k), 0, 0, 'R');
            $pdf->Cell(30, $bold ? 7 : 5.2, $t($v), 0, 1, 'R');
        }
        if ($parts['warning'] || $qrData['warn']) {
            $need(12);
            $warn();
        }

        // Tax table and SDC details on the left, verification QR code on the right. Kept together.
        $need(max(56, 24 + 5 * count($parts['taxes'])));
        $rule(2);
        $y = $pdf->GetY();
        $pdf->SetFont($f, 'B', 9);
        $color($lb);
        foreach ([['Label', 16], ['Name', 50], ['Rate', 24], ['Tax', 26]] as [$h, $w]) {
            $pdf->Cell($w, 5.5, $h, 'B', 0, $h === 'Rate' || $h === 'Tax' ? 'R' : 'L');
        }
        $pdf->Ln();
        $pdf->SetFont($f, '', 9);
        $color($tx);
        foreach ($parts['taxes'] as $x) {
            $pdf->Cell(16, 5, $t($x['label']), 0, 0);
            $pdf->Cell(50, 5, $t($x['name']), 0, 0);
            $pdf->Cell(24, 5, $t($x['rate']), 0, 0, 'R');
            $pdf->Cell(26, 5, $t($x['tax']), 0, 1, 'R');
        }
        $pdf->SetFont($f, 'B', 9);
        $pdf->Cell(90, 5.5, 'Total Tax', 'T', 0);
        $pdf->Cell(26, 5.5, $t($parts['tax_total']), 'T', 1, 'R');
        $pdf->Ln(2);
        foreach ($parts['sdc'] as [$k, $v]) {
            $pdf->SetFont($f, 'B', 9);
            $pdf->Cell(34, 5, $t($k . ':'), 0, 0);
            $pdf->SetFont($f, '', 9);
            $pdf->Cell(82, 5, $t($v), 0, 1);
        }
        $bottom = $pdf->GetY();
        if ($qrData['qr'] !== null && function_exists('imagecreatefromstring') && ($gif = @imagecreatefromstring($qrData['qr']))) {
            ob_start();
            imagepng($gif);
            if ($pdf->pngFromString((string)ob_get_clean(), 148, $y, 45, 45) && $qrData['url'] !== '') {
                $pdf->Link(148, $y, 45, 45, $qrData['url']);
            }
        }
        if ($qrData['url'] !== '') {
            $pdf->SetXY(140, $y + 45.5);
            $pdf->SetFont('Helvetica', 'U', 8.5);
            $pdf->SetTextColor(29, 78, 216);
            $pdf->Cell(61, 4.5, 'Verify this invoice with FRCS', 0, 0, 'C', false, $qrData['url']);
            $bottom = max($bottom, $y + 50);
        }
        $pdf->SetXY(15, max($bottom, $qrData['qr'] !== null ? $y + 46 : $bottom) + 2);

        $pdf->SetFont($f, 'B', 9);
        $color($tx);
        $pdf->Cell(0, 6, $t($parts['end']), 'TB', 1, 'C');
        if ($qrData['messages'] !== '') {
            $pdf->SetFont($f, '', 9);
            $pdf->MultiCell(0, 4.6, $t($qrData['messages']));
        }
        // Below the end of the fiscal invoice: which point of sale, version and serial issued it.
        $pdf->SetFont($f, '', 7.5);
        $pdf->Cell(0, 5, $t(PosIdentity::line((int)($doc['tenant_id'] ?? 0))), 0, 1, 'C');
        // FRCS asks for the buyer's signature on a copy of a refund.
        if ($doc['invoice_type'] === 'copy' && $doc['transaction_type'] === 'refund') {
            $need(14);
            $pdf->Ln(8);
            $pdf->SetFont($f, '', 9);
            $pdf->Cell(0, 5, 'Buyer signature: _______________________', 0, 1);
        }

        // What the company says is owing sits apart from the signed figures, which state how FRCS was told it was paid.
        if (!empty($extra['account'])) {
            $need(8 + 5.5 * count($extra['account']));
            $pdf->Ln(3);
            $pdf->SetFont($f, 'B', 9);
            $color($tx);
            $pdf->Cell(0, 5, 'Your account with us', 0, 1);
            foreach ($extra['account'] as $k => $v) {
                $pdf->SetTextColor(185, 28, 28);
                $pdf->Cell(40, 5.5, $t((string)$k), 0, 0);
                $pdf->Cell(40, 5.5, $t((string)$v), 0, 1);
            }
        }

        foreach ($extra['notes'] ?? [] as $h => $txt) {
            if (trim((string)$txt) === '') {
                continue;
            }
            $pdf->Ln(4);
            if (!is_int($h) && $h !== '') {
                $pdf->SetFont($f, 'B', 9);
                $color($tx);
                $pdf->Cell(0, 5, $h, 0, 1);
            }
            $pdf->SetFont($f, '', 9);
            $pdf->SetTextColor(71, 85, 105);
            $pdf->MultiCell(0, 4.6, $t(mb_substr(trim((string)$txt), 0, 1500)));
        }
    }

    /** @return list<string> $text (already in the font's encoding) cut into lines no wider than $width. */
    private static function wrap(PdfDoc $pdf, string $text, float $width): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $para) {
            $line = '';
            foreach (preg_split('/ +/', trim($para), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($pdf->GetStringWidth($try) <= $width) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') {
                    $out[] = $line;
                }
                while (strlen($word) > 1 && $pdf->GetStringWidth($word) > $width) {
                    $n = strlen($word) - 1;
                    while ($n > 1 && $pdf->GetStringWidth(substr($word, 0, $n)) > $width) {
                        $n--;
                    }
                    $out[] = substr($word, 0, $n);
                    $word = substr($word, $n);
                }
                $line = $word;
            }
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }
}
