<?php

declare(strict_types=1);

namespace App\Support;

/**
 * How a signed fiscal_documents row is shown. The FRCS journal is kept line for line; the QR code goes before its
 * closing line, and copy, pro forma and training documents get an enlarged "not a fiscal invoice" warning under
 * the total.
 */
final class FiscalReceipt
{
    public const WARNING = 'THIS IS NOT A FISCAL INVOICE';

    /**
     * @return array{number:string,warn:bool,lines:list<array{0:string,1:bool}>,qr_at:int,qr:?string,url:string,messages:string}
     *         lines are [text, enlarged]; qr is the QR image bytes; url is '' unless it is an https address
     */
    public static function parts(array $doc): array
    {
        $r = json_decode((string)($doc['response_json'] ?? ''), true);
        $r = is_array($r) ? $r : [];
        $str = static function (string $k) use ($r): string {
            $v = $r[$k] ?? null;
            return is_string($v) ? $v : '';
        };

        $text = rtrim(str_replace(["\r\n", "\r"], "\n", $str('journal')), "\n");
        $lines = $text === '' ? [] : array_map(static fn (string $l): array => [$l, false], explode("\n", $text));
        $warn = in_array($doc['invoice_type'] ?? '', ['copy', 'training', 'proforma'], true);
        if ($warn) {
            $total = null;
            foreach ($lines as $i => [$l]) {
                if (preg_match('/^\s*Total (?!Tax)/i', $l)) {
                    $total = $i;
                    break;
                }
            }
            $done = false;
            foreach ($lines as $i => [$l]) {
                if (($total === null || $i > $total) && stripos($l, self::WARNING) !== false) {
                    $lines[$i] = [trim($l, " =-"), true];
                    $done = true;
                }
            }
            if (!$done) {
                array_splice($lines, $total === null ? count($lines) : $total + 1, 0, [[self::WARNING, true]]);
            }
        }

        // FRCS asks for the buyer's signature on a copy of a refund.
        if (($doc['invoice_type'] ?? '') === 'copy' && ($doc['transaction_type'] ?? '') === 'refund') {
            $lines[] = ['', false];
            $lines[] = ['Buyer signature: _______________________', false];
        }

        // The QR code belongs just before the closing "==== END OF ... ====" line.
        $qrAt = count($lines);
        for ($i = count($lines) - 1; $i > 0; $i--) {
            if (preg_match('/^=.*=\s*$/', $lines[$i][0])) {
                $qrAt = $i;
                break;
            }
        }

        $qr = base64_decode($str('verificationQRCode'), true);
        $url = $str('verificationUrl');
        $messages = trim($str('messages'));
        return [
            'number'   => (string)($doc['sdc_invoice_number'] ?? ''),
            'warn'     => $warn,
            'lines'    => $lines,
            'qr_at'    => $qrAt,
            'qr'       => $qr !== false && str_starts_with($qr, 'GIF8') ? $qr : null,
            'url'      => preg_match('#^https://\S+$#i', $url) ? $url : '',
            'messages' => $messages !== '' && strcasecmp($messages, 'Success') !== 0 && !str_contains($text, $messages) ? $messages : '',
        ];
    }

    /** One signed document for a web page. Everything is escaped. */
    public static function html(array $doc): string
    {
        $p = self::parts($doc);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $pre = static fn (string $s): string => '<pre style="margin:0;font-family:\'Courier New\',Courier,monospace;font-size:13px;line-height:1.25;color:#000;background:none;border:0;padding:0;overflow:visible">' . $s . '</pre>';
        $qr = '';
        if ($p['qr'] !== null) {
            $img = '<img alt="FRCS verification QR code" style="width:45mm;height:45mm;image-rendering:pixelated;margin:6px auto;display:block" src="data:image/gif;base64,' . base64_encode($p['qr']) . '">';
            $qr = $p['url'] !== '' ? '<a href="' . $e($p['url']) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>' : $img;
        }
        // Runs of ordinary lines share one <pre>; the QR code and the enlarged warning break the run.
        $parts = [];
        $run = [];
        foreach ($p['lines'] as $i => [$line, $big]) {
            if ($i === $p['qr_at'] || $big) {
                $parts[] = $run ? $pre(implode('', $run)) : '';
                $run = [];
            }
            if ($i === $p['qr_at']) {
                $parts[] = $qr;
            }
            if ($big) {
                $parts[] = '<div style="font:bold 2.6rem/1.15 \'Courier New\',Courier,monospace;color:#000;text-align:center">' . $e($line) . '</div>';
            } else {
                $run[] = $e($line) . "\n";
            }
        }
        $parts[] = $run ? $pre(implode('', $run)) : '';
        if ($p['qr_at'] >= count($p['lines'])) {
            $parts[] = $qr;
        }
        $out = implode('', $parts);
        if ($p['messages'] !== '') {
            $out .= $pre($e($p['messages']));
        }
        // FRCS leaves GTINs out of its text; they are listed below the end of the fiscal invoice, which is not edited.
        $gtins = '';
        foreach ((array)(json_decode((string)($doc['request_json'] ?? ''), true)['items'] ?? []) as $it) {
            if (!empty($it['gtin'])) {
                $gtins .= 'GTIN ' . $it['gtin'] . '  ' . mb_substr((string)($it['name'] ?? ''), 0, 40) . "\n";
            }
        }
        if ($gtins !== '') {
            $out .= $pre($e($gtins));
        }
        if (($no = self::documentNo($doc)) !== '') {
            $out .= '<div style="font:11px \'Courier New\',Courier,monospace;text-align:center;color:#000;margin-top:4px">' . $e($no) . '</div>';
        }
        $out .= '<div style="font:11px \'Courier New\',Courier,monospace;text-align:center;color:#000;margin-top:4px">' . $e(PosIdentity::line((int)($doc['tenant_id'] ?? 0))) . '</div>';
        if ($p['url'] !== '') {
            $out .= '<div class="small text-center mt-1"><a href="' . $e($p['url']) . '" target="_blank" rel="noopener noreferrer">Verify this invoice with FRCS</a></div>';
        }
        return '<div class="nv-fiscal-receipt" style="display:inline-block;min-width:42ch;max-width:100%;overflow-x:auto;background:#fff;text-align:left;padding:8px;border:1px solid #cbd5e1;margin:0 8px 8px 0;vertical-align:top;page-break-inside:avoid">' . $out . '</div>';
    }

    /** The ERP's own number for what was sold: the POS Number line carries the accreditation once there is one. */
    private static function documentNo(array $doc): string
    {
        $id = (int)($doc['source_id'] ?? 0);
        $from = [
            'invoice' => ['Invoice no', 'invoice_list', 'invoice_no', 'id'],
            'credit_note' => ['Credit note no', 'credit_notes', 'note_no', 'id'],
            'advance' => ['Receipt no', 'payment_list', 'payment_no', 'id'],
            'sales_order' => ['Order no', 'sales_order_list', 'order_no', 'id'],
        ][(string)($doc['source_type'] ?? '')] ?? null;
        $db = $GLOBALS['conn'] ?? null;   // set by config.php; the receipt renderers are given no connection
        if (!$from || !$db instanceof \mysqli) {
            return '';
        }
        [$label, $table, $column, $key] = $from;
        $q = $db->query("SELECT {$column} FROM {$table} WHERE {$key} = {$id} AND tenant_id = " . (int)($doc['tenant_id'] ?? 0));
        $no = (string)($q ? ($q->fetch_row()[0] ?? '') : '');
        return $no === '' ? '' : $label . ': ' . $no;
    }
}
