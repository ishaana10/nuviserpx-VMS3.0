<?php

declare(strict_types=1);

namespace App\Services;

use mysqli;

/**
 * The fiscal report for a day or a period, added up from what was actually sent to and signed by FRCS
 * (fiscal_documents.request_json and response_json), by the date FRCS signed (Fiji time). Read only.
 */
final class FiscalReportService
{
    public const INVOICE_TYPES = [0 => 'Normal', 1 => 'Proforma', 2 => 'Copy', 3 => 'Training', 4 => 'Advance'];
    public const TRANSACTION_TYPES = [0 => 'Sale', 1 => 'Refund'];
    public const PAYMENT_TYPES = [0 => 'Other', 1 => 'Cash', 2 => 'Card', 3 => 'Cheque', 4 => 'Wire transfer', 5 => 'Voucher', 6 => 'Mobile money'];
    /** Only these invoice types count as money: copies, proformas and training documents do not. */
    private const COUNTED = [0, 4];
    /** The ERP document a fiscal record was made for (fiscal_documents f). */
    private const SOURCES = "LEFT JOIN invoice_list i ON f.source_type = 'invoice' AND i.id = f.source_id AND i.tenant_id = f.tenant_id
            LEFT JOIN credit_notes c ON f.source_type = 'credit_note' AND c.id = f.source_id AND c.tenant_id = f.tenant_id
            LEFT JOIN sales_order_list o ON f.source_type = 'sales_order' AND o.id = f.source_id AND o.tenant_id = f.tenant_id
            LEFT JOIN payment_list pm ON f.source_type = 'advance' AND pm.id = f.source_id AND pm.tenant_id = f.tenant_id";

    public function __construct(private readonly mysqli $conn) {}

    /**
     * @return array{environment:string,counts:array<int,array<int,int>>,sales:float,refunds:float,
     *   payments:array<int,array{sale:float,refund:float}>,
     *   taxes:list<array{label:string,name:string,rate:?float,sale:float,refund:float,sale_tax:float,refund_tax:float}>,
     *   no_tax_detail:int,documents:list<array<string,mixed>>,missing:list<array<string,mixed>>,external:int,other_environment:int}
     */
    public function build(int $tenantId, string $from, string $to): array
    {
        $env = (string)((new VmsSettingsService($this->conn))->get($tenantId)['environment'] ?? '');
        $out = ['environment' => $env, 'counts' => [], 'sales' => 0.0, 'refunds' => 0.0, 'payments' => [], 'taxes' => [],
            'no_tax_detail' => 0, 'documents' => [], 'missing' => [], 'external' => 0, 'other_environment' => 0];
        foreach (array_keys(self::INVOICE_TYPES) as $i) {
            $out['counts'][$i] = [0 => 0, 1 => 0];
        }
        $cents = ['sales' => 0, 'refunds' => 0, 'payments' => [], 'taxes' => []];

        // A day either side is read, because the time FRCS returns may be written in another offset.
        $low = date('Y-m-d', strtotime($from . ' -1 day'));
        $high = date('Y-m-d', strtotime($to . ' +1 day'));
        $s = $this->conn->prepare("SELECT f.*, i.invoice_no, c.note_no, o.order_no, pm.payment_no FROM fiscal_documents f " . self::SOURCES . "
            WHERE f.tenant_id = ? AND f.status IN ('signed','external')
              AND LEFT(COALESCE(NULLIF(f.sdc_time, ''), f.created_at), 10) BETWEEN ? AND ? ORDER BY f.id");
        $s->bind_param('iss', $tenantId, $low, $high);
        $s->execute();
        $zone = new \DateTimeZone(date_default_timezone_get());
        $found = [];
        $res = $s->get_result();
        while ($d = $res->fetch_assoc()) {
            try {
                $at = (new \DateTimeImmutable((string)($d['sdc_time'] ?: $d['created_at']), $zone))->setTimezone($zone);
            } catch (\Exception) {
                $at = new \DateTimeImmutable((string)$d['created_at'], $zone);
            }
            $day = $at->format('Y-m-d');
            if ($day < $from || $day > $to) {
                continue;
            }
            if ($d['status'] === 'external') {
                $out['external']++;
                continue;
            }
            // Test documents never mix into the real figures, nor the other way round.
            if ($d['environment'] !== '' && $env !== '' && $d['environment'] !== $env) {
                $out['other_environment']++;
                continue;
            }
            $found[] = [$at, $d];
        }
        usort($found, static fn (array $a, array $b): int => [$a[0]->getTimestamp(), (int)$a[1]['id']] <=> [$b[0]->getTimestamp(), (int)$b[1]['id']]);

        foreach ($found as [$at, $d]) {
            $req = json_decode((string)$d['request_json'], true);
            $req = is_array($req) ? $req : [];
            $resp = json_decode((string)$d['response_json'], true);
            $resp = is_array($resp) ? $resp : [];
            $type = self::code($req['invoiceType'] ?? $d['invoice_type'], self::INVOICE_TYPES);
            $tx = self::code($req['transactionType'] ?? $d['transaction_type'], self::TRANSACTION_TYPES);
            $side = $tx === 1 ? 'refund' : 'sale';
            $counted = in_array($type, self::COUNTED, true);
            $total = self::cents($d['total'] ?? 0);
            $out['counts'][$type][$tx]++;
            if ($counted) {
                $cents[$side . 's'] += $total;
            }

            $paidBy = [];
            foreach ((array)($req['payment'] ?? []) as $p) {
                $pt = self::code($p['paymentType'] ?? 0, self::PAYMENT_TYPES);
                $amount = self::cents($p['amount'] ?? 0);
                $paidBy[] = self::PAYMENT_TYPES[$pt] . ' ' . number_format($amount / 100, 2);
                if ($counted) {
                    $cents['payments'][$pt] ??= ['sale' => 0, 'refund' => 0];
                    $cents['payments'][$pt][$side] += $amount;
                }
            }

            if ($counted) {
                $names = [];
                // The tax FRCS worked out, per label.
                foreach ((array)($resp['taxItems'] ?? []) as $t) {
                    $label = (string)($t['label'] ?? '');
                    $rate = isset($t['rate']) ? (float)$t['rate'] : null;
                    $key = $label . '|' . ($rate === null ? '' : number_format($rate, 2));
                    $cents['taxes'][$key] ??= self::row($label, (string)($t['categoryName'] ?? ''), $rate);
                    $cents['taxes'][$key][$side . '_tax'] += self::cents($t['amount'] ?? 0);
                    $names[$label] = $key;
                }
                if (empty($resp['taxItems'])) {
                    $out['no_tax_detail']++;
                }
                // What was sold under each label, from the lines that were signed.
                foreach ((array)($req['items'] ?? []) as $it) {
                    $label = implode(', ', array_map('strval', (array)($it['labels'] ?? [])));
                    $key = $names[$label] ?? ($label . '|');
                    $cents['taxes'][$key] ??= self::row($label, '', null);
                    $cents['taxes'][$key][$side] += self::cents($it['totalAmount'] ?? 0);
                }
            }

            $out['documents'][] = ['time' => $at->format('Y-m-d H:i:s'), 'number' => (string)$d['sdc_invoice_number'],
                'invoice_type' => $type, 'transaction_type' => $tx, 'total' => $total / 100, 'payments' => implode(', ', $paidBy),
                'document' => self::documentName($d),
                'reference' => (string)($req['referentDocumentNumber'] ?? '')];
        }

        // A label known by its rate in one document and without it in another is still one row.
        foreach ($cents['taxes'] as $key => $row) {
            if ($row['rate'] !== null || $row['sale_tax'] || $row['refund_tax']) {
                continue;
            }
            foreach ($cents['taxes'] as $other => $o) {
                if ($other !== $key && $o['label'] === $row['label'] && $o['rate'] !== null) {
                    $cents['taxes'][$other]['sale'] += $row['sale'];
                    $cents['taxes'][$other]['refund'] += $row['refund'];
                    unset($cents['taxes'][$key]);
                    break;
                }
            }
        }
        ksort($cents['taxes']);
        foreach ($cents['taxes'] as $row) {
            foreach (['sale', 'refund', 'sale_tax', 'refund_tax'] as $k) {
                $row[$k] /= 100;
            }
            $out['taxes'][] = $row;
        }
        ksort($cents['payments']);
        foreach ($cents['payments'] as $k => $p) {
            $out['payments'][$k] = ['sale' => $p['sale'] / 100, 'refund' => $p['refund'] / 100];
        }
        $out['sales'] = $cents['sales'] / 100;
        $out['refunds'] = $cents['refunds'] / 100;
        $out['missing'] = $this->missing($tenantId, $from, $to);
        return $out;
    }

    /** Documents raised in the period that have no FRCS signature: queued, needing attention, or never tried. */
    private function missing(int $tenantId, string $from, string $to): array
    {
        $start = $from . ' 00:00:00';
        $end = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
        $s = $this->conn->prepare("SELECT f.created_at AS raised, f.invoice_type, f.transaction_type, f.status, f.needs_action, f.error_message, f.source_type, f.source_id,
                i.invoice_no, c.note_no, o.order_no, COALESCE(i.total, c.total, o.total, t.total) AS amount
            FROM fiscal_documents f " . self::SOURCES . "
            LEFT JOIN training_sales t ON f.source_type = 'training' AND t.id = f.source_id AND t.tenant_id = f.tenant_id
            WHERE f.tenant_id = ? AND f.status IN ('failed','pending') AND f.created_at >= ? AND f.created_at < ?
            UNION ALL
            SELECT i.date_created, 'normal', 'sale', 'unsent', 0, NULL, 'invoice', i.id, i.invoice_no, NULL, NULL, i.total
            FROM invoice_list i JOIN vms_settings v ON v.tenant_id = i.tenant_id AND v.enabled = 1
            WHERE i.tenant_id = ? AND i.status NOT IN ('draft','cancelled') AND i.date_created >= v.enabled_at AND i.date_created >= ? AND i.date_created < ?
              AND NOT EXISTS (SELECT 1 FROM fiscal_documents f WHERE f.tenant_id = i.tenant_id AND f.source_type = 'invoice' AND f.source_id = i.id)
            ORDER BY raised");
        $s->bind_param('ississ', $tenantId, $start, $end, $tenantId, $start, $end);
        $s->execute();
        $out = [];
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
            $out[] = ['raised' => (string)$d['raised'],
                'document' => self::documentName($d),
                'invoice_type' => self::code($d['invoice_type'], self::INVOICE_TYPES),
                'transaction_type' => self::code($d['transaction_type'], self::TRANSACTION_TYPES),
                'amount' => $d['amount'] === null ? null : (float)$d['amount'],
                'state' => (int)$d['needs_action'] ? 'Needs attention' : 'Queued',
                'why' => (string)($d['error_message'] ?? 'Not yet sent to FRCS.')];
        }
        return $out;
    }

    private static function documentName(array $d): string
    {
        return (string)($d['invoice_no'] ?? $d['note_no'] ?? $d['order_no'] ?? $d['payment_no'] ?? ($d['source_type'] === 'training' ? 'TRAINING-' . $d['source_id'] : $d['source_type'] . ' #' . $d['source_id']));
    }

    private static function row(string $label, string $name, ?float $rate): array
    {
        return ['label' => $label, 'name' => $name, 'rate' => $rate, 'sale' => 0, 'refund' => 0, 'sale_tax' => 0, 'refund_tax' => 0];
    }

    /**
     * The signed documents whose SDC number, own number or reference contains the text.
     *
     * @param list<array<string,mixed>> $documents
     * @return list<array<string,mixed>>
     */
    public static function matching(array $documents, string $q): array
    {
        $q = trim($q);
        return $q === '' ? $documents : array_values(array_filter($documents,
            static fn (array $d): bool => mb_stripos($d['number'] . "\n" . $d['document'] . "\n" . $d['reference'], $q) !== false));
    }

    /** A type given as its FRCS number or its name. @param array<int,string> $names */
    private static function code(mixed $value, array $names): int
    {
        if (is_numeric($value)) {
            return isset($names[(int)$value]) ? (int)$value : 0;
        }
        $want = strtolower(str_replace(' ', '', (string)$value));
        foreach ($names as $code => $name) {
            if (strtolower(str_replace(' ', '', $name)) === $want) {
                return $code;
            }
        }
        return 0;
    }

    /** Whole cents, without the sign: the transaction type says which way the money went. */
    private static function cents(mixed $v): int
    {
        return (int)round(abs((float)$v) * 100);
    }
}
