<?php

declare(strict_types=1);

namespace App\Support;

/** One signed FRCS document on screen, in the company's invoice style. Same values as the PDF; everything escaped. */
final class FiscalInvoiceHtml
{
    /** @param array<string,mixed> $parts FiscalJournal::of($doc) */
    public static function block(array $doc, array $parts, array $descriptions = []): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $q = FiscalReceipt::parts($doc);
        $warn = $parts['warning'] || $q['warn']
            ? '<div class="text-center font-weight-bold my-2" style="font-size:2rem;color:#000">' . $e(FiscalReceipt::WARNING) . '</div>' : '';
        $band = static fn (string $s): string => '<div class="text-center font-weight-bold border-top border-bottom py-1 my-2">' . $s . '</div>';

        $seller = '';
        foreach ($parts['header'] as $i => $line) {
            $seller .= ($i === 0 ? 'TIN: ' : '') . $e($line) . '<br>';
        }
        $meta = '';
        foreach ($parts['meta'] as [$k, $v]) {
            $meta .= '<b>' . $e($k) . ':</b> ' . $e($v) . '<br>';
        }
        $items = '';
        foreach ($parts['items'] as $n => $it) {
            $desc = trim((string)($descriptions[$n] ?? ''));
            $gtin = (string)($it['gtin'] ?? '');
            $items .= '<tr><td><strong>' . $e($it['name']) . '</strong>' . ($gtin !== '' ? '<br><small>GTIN: ' . $e($gtin) . '</small>' : '') . ($desc !== '' ? '<br><small class="text-muted">' . $e($desc) . '</small>' : '')
                . '</td><td class="text-right">' . $e($it['label']) . '</td><td class="text-right">' . $e($it['qty']) . '</td><td class="text-right">' . $e($it['price'])
                . '</td><td class="text-right">' . $e($it['total']) . '</td></tr>';
        }
        $totals = '';
        foreach ($parts['totals'] as $i => [$k, $v]) {
            $totals .= '<div class="d-flex justify-content-end' . ($i === 0 ? ' h5 font-weight-bold text-inv-label' : '') . '"><span class="mr-4">' . $e($k) . '</span><span style="min-width:110px" class="text-right">' . $e($v) . '</span></div>';
        }
        $taxes = '';
        foreach ($parts['taxes'] as $x) {
            $taxes .= '<tr><td>' . $e($x['label']) . '</td><td>' . $e($x['name']) . '</td><td class="text-right">' . $e($x['rate']) . '</td><td class="text-right">' . $e($x['tax']) . '</td></tr>';
        }
        $sdc = '';
        foreach ($parts['sdc'] as [$k, $v]) {
            $sdc .= '<b>' . $e($k) . ':</b> ' . $e($v) . '<br>';
        }
        $qr = '';
        if ($q['qr'] !== null) {
            $qr = '<img alt="FRCS verification QR code" style="width:45mm;height:45mm;image-rendering:pixelated" src="data:image/gif;base64,' . base64_encode($q['qr']) . '">';
        }
        if ($q['url'] !== '') {
            $link = 'href="' . $e($q['url']) . '" target="_blank" rel="noopener noreferrer"';
            $qr = ($qr !== '' ? '<a ' . $link . '>' . $qr . '</a><br>' : '') . '<a class="small" ' . $link . '>Verify this invoice with FRCS</a>';
        }

        return '<div class="nv-fiscal-invoice text-left w-100 mb-4">'
            . $band($e($parts['begin'] . '  -  ' . $parts['type'])) . $warn
            . '<div class="row small mb-3"><div class="col-md-6"><div class="text-uppercase font-weight-bold text-muted">Seller (FRCS registration)</div>' . $seller . '</div><div class="col-md-6">' . $meta . '</div></div>'
            . '<div class="table-responsive"><table class="table inv-table table-sm"><thead><tr><th>Description</th><th class="text-right">Label</th><th class="text-right">Qty</th><th class="text-right">Price</th><th class="text-right">Amount</th></tr></thead><tbody>' . $items . '</tbody></table></div>'
            . $totals . $warn
            . '<div class="row border-top mt-3 pt-3"><div class="col-md-8"><table class="table table-sm small"><thead><tr><th>Label</th><th>Name</th><th class="text-right">Rate</th><th class="text-right">Tax</th></tr></thead><tbody>' . $taxes
            . '<tr><th colspan="3">Total Tax</th><th class="text-right">' . $e($parts['tax_total']) . '</th></tr></tbody></table><p class="small mb-0">' . $sdc . '</p></div>'
            . '<div class="col-md-4 text-center">' . $qr . '</div></div>'
            . $band($e($parts['end']))
            . ($q['messages'] !== '' ? '<p class="small">' . $e($q['messages']) . '</p>' : '')
            . '<p class="small text-muted text-center mb-0">' . $e(PosIdentity::line((int)($doc['tenant_id'] ?? 0))) . '</p>'
            . '</div>';
    }
}
