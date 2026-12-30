<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\FiscalisationService;

/** One sale paid by several methods: the list kept on the invoice and the "payment" list sent to FRCS. */
final class SplitPayment
{
    public const MAX_ROWS = 10;

    /**
     * The rows a form sent, which must come to the document total to the cent.
     *
     * @return array{rows?:list<array{type:string,amount:float}>,error?:string}
     */
    public static function parse(mixed $types, mixed $amounts, float $total): array
    {
        if (!is_array($types) || !is_array($amounts) || count($types) !== count($amounts)) {
            return ['error' => 'Enter a method and an amount for each part of the split payment.'];
        }
        $rows = [];
        $cents = 0;
        foreach ($types as $k => $type) {
            $amount = $amounts[$k] ?? null;
            if (!is_string($type) || !isset(FiscalisationService::PAYMENT_TYPES[$type])) {
                return ['error' => 'Choose a payment method for each part of the split payment.'];
            }
            if (!is_scalar($amount) || preg_match('/^(\d{1,10}(\.\d{0,2})?|\.\d{1,2})$/D', trim((string)$amount)) !== 1 || (float)$amount <= 0) {
                return ['error' => 'Each split payment amount must be above zero, with at most two decimals.'];
            }
            $cents += (int)round((float)$amount * 100);
            $rows[] = ['type' => $type, 'amount' => round((float)$amount, 2)];
        }
        if (count($rows) < 2 || count($rows) > self::MAX_ROWS) {
            return ['error' => 'A split payment has from 2 to ' . self::MAX_ROWS . ' parts.'];
        }
        if ($cents !== (int)round($total * 100)) {
            return ['error' => 'The split payment comes to ' . number_format($cents / 100, 2) . ' but the total is ' . number_format($total, 2) . '.'];
        }
        return ['rows' => $rows];
    }

    /** @return list<array{type:string,amount:float}> the list stored on an invoice */
    public static function stored(mixed $json): array
    {
        $rows = [];
        foreach ((array)json_decode((string)$json, true) as $r) {
            if (isset($r['type'], $r['amount']) && isset(FiscalisationService::PAYMENT_TYPES[$r['type']])) {
                $rows[] = ['type' => (string)$r['type'], 'amount' => (float)$r['amount']];
            }
        }
        return $rows;
    }

    /**
     * The FRCS payment list for an invoice, one entry for each payment type.
     *
     * @return list<array{amount:float,paymentType:int}>|string the list, or why it cannot be sent
     */
    public static function forInvoice(array $inv): array|string
    {
        $total = round((float)$inv['total'], 2);
        if (($inv['fiscal_payment_type'] ?? '') !== 'split') {
            // Raised on credit terms: how it will be paid is not yet known.
            $type = FiscalisationService::PAYMENT_TYPES[(string)($inv['fiscal_payment_type'] ?? '')] ?? FiscalisationService::PAYMENT_TYPES['other'];
            return [['amount' => $total, 'paymentType' => $type]];
        }
        $by = [];
        foreach (self::stored($inv['fiscal_payments'] ?? '') as $r) {
            $t = FiscalisationService::PAYMENT_TYPES[$r['type']];
            $by[$t] = ($by[$t] ?? 0) + (int)round($r['amount'] * 100);
        }
        if (array_sum($by) !== (int)round($total * 100)) {
            return 'The split payment does not add up to the invoice total. Edit the invoice and correct it.';
        }
        $out = [];
        foreach ($by as $type => $cents) {
            $out[] = ['amount' => $cents / 100, 'paymentType' => $type];
        }
        return $out;
    }

    /**
     * A refund of a sale paid by several methods: the same methods, in proportion, adding up to the refunded total.
     *
     * @param list<array{amount:float|int,paymentType:int}> $sold
     * @return list<array{amount:float,paymentType:int}>
     */
    public static function refund(array $sold, float $total): array
    {
        $out = [];
        foreach (FiscalisationService::spread(array_map('floatval', array_column($sold, 'amount')), round($total, 2)) as $i => $amount) {
            if ($amount > 0) {
                $out[] = ['amount' => $amount, 'paymentType' => (int)$sold[$i]['paymentType']];
            }
        }
        return $out;
    }
}
