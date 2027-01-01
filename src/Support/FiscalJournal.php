<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The FRCS journal (the signed textual representation) read into named parts, so it can be laid out in the
 * company's own invoice format. Every value is kept exactly as FRCS printed it. Every line must be recognised:
 * a single unknown line gives null, and the caller then prints the whole journal as it is.
 */
final class FiscalJournal
{
    private const META = '/^(Cashier|Cashier TIN|Buyer|Buyer TIN|Buyer ID|Buyers Cost Center|Buyer\'s Cost Center|Cost Center|POS Number|POS Time|Ref No|Ref DT|Referent[^:]*|ESIR[^:]*):\s*(.*)$/i';

    /**
     * @return array{begin:string,header:list<string>,meta:list<array{0:string,1:string}>,type:string,
     *   items:list<array{name:string,label:string,price:string,qty:string,total:string}>,
     *   totals:list<array{0:string,1:string}>,warning:bool,taxes:list<array{label:string,name:string,rate:string,tax:string}>,
     *   tax_total:string,sdc:list<array{0:string,1:string}>,end:string}|null
     */
    public static function parse(string $journal, ?array $sent = null): ?array
    {
        $lines = explode("\n", rtrim(str_replace(["\r\n", "\r"], "\n", $journal), "\n"));
        $p = ['begin' => '', 'header' => [], 'meta' => [], 'type' => '', 'items' => [], 'totals' => [], 'warning' => false,
            'taxes' => [], 'tax_total' => '', 'sdc' => [], 'end' => ''];
        $state = 'begin';
        $name = '';
        $full = false;
        foreach ($lines as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            $rule = preg_match('/^(=+|-+)$/', $line) === 1;
            if ($state === 'begin') {
                if (!preg_match('/^=+\s*(.+?)\s*=+$/', $line, $m)) {
                    return null;
                }
                $p['begin'] = $m[1];
                $state = 'header';
            } elseif ($state === 'header' || $state === 'meta') {
                if (preg_match(self::META, $line, $m)) {
                    $p['meta'][] = [$m[1], $m[2]];
                    $state = 'meta';
                } elseif (preg_match('/^-+\s*([A-Z][A-Z ]*?)\s*-+$/', $line, $m)) {
                    $p['type'] = $m[1];
                    $state = 'columns';
                } elseif ($state === 'header') {
                    $p['header'][] = $line;
                } else {
                    return null;
                }
            } elseif ($state === 'columns') {
                if (preg_match('/^Name\s+Price\s+Qty\.?\s+Total$/i', $line)) {
                    $state = 'items';
                } elseif (!$rule && strcasecmp($line, 'Items') !== 0) {
                    return null;
                }
            } elseif ($state === 'items') {
                if ($rule && $line[0] === '=') {
                    continue;
                }
                if ($rule) {
                    if ($name !== '' || !$p['items'] || ($sent !== null && count($p['items']) !== count($sent))) {
                        return null;
                    }
                    $state = 'totals';
                } elseif ($name !== '' && preg_match('/^([\d.,]+)\s+([\d.,]+)\s+(-?[\d.,]+)$/', $line, $m)) {
                    $label = '';
                    $name = trim($name);
                    if (preg_match('/^(.*?)\s*\(([^()]{1,4})\)$/u', $name, $n)) {
                        [$name, $label] = [$n[1], $n[2]];
                    }
                    // FRCS cuts a long name at 40 columns, losing where the spaces were: the name we sent says. It also
                    // catches any other line that has run into an item, which then refuses the layout.
                    if ($sent !== null) {
                        $want = (string)($sent[count($p['items'])] ?? '');
                        $bare = static fn (string $s): string => (string)preg_replace('/\s+/u', '', $s);
                        if ($want === '' || $bare($want) !== $bare($name)) {
                            return null;
                        }
                        $name = trim((string)preg_replace('/[\r\n\t]+/', ' ', $want));
                    }
                    $p['items'][] = ['name' => $name, 'label' => $label, 'price' => $m[1], 'qty' => $m[2], 'total' => $m[3]];
                    $name = '';
                } else {
                    // A long name runs over several lines; a line filled to the edge was cut inside a word.
                    $name = $name === '' ? ltrim($raw) : ($full ? $name . $raw : rtrim($name) . ' ' . $line);
                    $full = mb_strlen(rtrim($raw)) >= 40;
                }
            } elseif ($state === 'totals') {
                if ($rule) {
                    $state = $line[0] === '=' ? 'tax_head' : 'totals';
                } elseif (preg_match('/^([^:]+):\s*(-?[\d.,]+)$/', $line, $m)) {
                    $p['totals'][] = [$m[1], $m[2]];
                } else {
                    return null;
                }
            } elseif ($state === 'tax_head') {
                if (stripos($line, FiscalReceipt::WARNING) !== false) {
                    $p['warning'] = true;
                } elseif (preg_match('/^Label\s+Name\s+Rate\s+Tax$/i', $line)) {
                    $state = 'taxes';
                } elseif (!$rule) {
                    return null;
                }
            } elseif ($state === 'taxes') {
                if (preg_match('/^Total Tax:\s*(-?[\d.,]+)$/i', $line, $m)) {
                    $p['tax_total'] = $m[1];
                    $state = 'sdc';
                } elseif (preg_match('/^(\S+)\s+(.+?)\s+([\d.,]+%|\$?[\d.,]+)\s+(-?[\d.,]+)$/u', $line, $m)) {
                    $p['taxes'][] = ['label' => $m[1], 'name' => trim($m[2]), 'rate' => $m[3], 'tax' => $m[4]];
                } elseif (!$rule) {
                    return null;
                }
            } elseif ($state === 'sdc') {
                if ($rule) {
                    continue;
                }
                if (preg_match('/^(SDC Time|SDC Invoice No|Invoice Counter):\s*(.+)$/i', $line, $m)) {
                    $p['sdc'][] = [$m[1], $m[2]];
                } elseif (preg_match('/^=+\s*(.+?)\s*=+$/', $line, $m)) {
                    $p['end'] = $m[1];
                    $state = 'done';
                } else {
                    return null;
                }
            } else {
                return null;
            }
        }
        return $state === 'done' && $p['header'] && $p['totals'] && count($p['sdc']) === 3 ? $p : null;
    }

    /** @return array<string,mixed>|null the parts of a signed fiscal_documents row, null when it cannot be laid out */
    public static function of(array $doc): ?array
    {
        $r = json_decode((string)($doc['response_json'] ?? ''), true);
        $j = is_array($r) && is_string($r['journal'] ?? null) ? $r['journal'] : '';
        $q = json_decode((string)($doc['request_json'] ?? ''), true);
        $sent = array_map('strval', array_column((array)($q['items'] ?? []), 'name'));
        $p = $j === '' || !$sent ? null : self::parse($j, $sent);
        if ($p !== null) {
            // FRCS leaves the GTIN out of the journal, so it comes from what was sent, item for item.
            foreach (array_values((array)$q['items']) as $n => $it) {
                $p['items'][$n]['gtin'] = (string)($it['gtin'] ?? '');
            }
        }
        return $p;
    }
}
