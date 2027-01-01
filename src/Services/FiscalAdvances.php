<?php

declare(strict_types=1);

namespace App\Services;

/**
 * FRCS Advance invoices (guideline 10.1): money received before supply is signed as an Advance Sale and, when given
 * back, an Advance Refund. Each advance of an order refers to the one before it; the final Normal Sale refers to the
 * last and shows only what the advances did not cover. Used by FiscalisationService.
 */
trait FiscalAdvances
{
    /** Sign the Advance Sale of a receipt. Null when signing is off or there is no such advance. */
    public function signAdvance(int $tenantId, int $paymentId): ?array
    {
        $a = AdvanceService::one($this->conn, $tenantId, $paymentId);
        if (!$a || $a['status'] === 'cancelled' || !$this->enabled($tenantId)) {
            return null;
        }
        return $this->sign($tenantId, 'advance', $paymentId, 'advance', 'sale', 0, fn () => $this->advanceRequest($tenantId, $a));
    }

    /** The Advance Refund of a signed advance that has been refunded or cancelled. Null when it was never signed. */
    public function refundAdvance(int $tenantId, int $paymentId): ?array
    {
        $a = AdvanceService::one($this->conn, $tenantId, $paymentId);
        $orig = $this->find($tenantId, 'advance', $paymentId, 'advance', 'sale');
        if (!$a || $a['status'] !== 'cancelled' || !$orig || $orig['status'] !== 'signed') {
            return null;
        }
        return $this->sign($tenantId, 'advance', $paymentId, 'advance', 'refund', 0, fn () => $this->advanceRefundRequest($a, $orig));
    }

    /** Money given back refers to the buyer; an advance entered in error is cancelled with the seller's TIN (10.2). */
    private function advanceRefundRequest(array $a, array $orig): array|string
    {
        return (int)$a['by_mistake'] ? $this->cancellation($orig, 'refund', 'advance') : $this->mirror($orig, 'advance', 'refund');
    }

    private function advanceRequest(int $tenantId, array $a): array|string
    {
        $s = $this->conn->prepare('SELECT tin FROM party_list WHERE id = ? AND tenant_id = ?');
        $party = (int)$a['party_id'];
        $s->bind_param('ii', $party, $tenantId);
        $s->execute();
        $body = $this->base($tenantId, (string)$a['payment_no'], (string)($s->get_result()->fetch_row()[0] ?? ''));
        if (is_string($body)) {
            return $body;
        }
        $body['invoiceType'] = self::INVOICE_TYPES['advance'];
        $before = null;
        foreach (AdvanceService::ofOrder($this->conn, $tenantId, (int)$a['order_id']) as $o) {
            if ((int)$o['payment_id'] >= (int)$a['payment_id'] || $o['status'] === 'cancelled') {
                continue;
            }
            $signed = $this->signedAdvance($tenantId, (int)$o['payment_id']);
            if (is_string($signed)) {
                return $signed;
            }
            $before = $signed ?? $before;
        }
        if ($before) {
            $body['referentDocumentNumber'] = $before['sdc_invoice_number'];
            $body['referentDocumentDT'] = $before['sdc_time'];
        }
        $amount = (float)$a['amount'];
        $items = $this->items($tenantId, AdvanceService::lines($this->conn, $tenantId, (int)$a['order_id'], $amount), $amount);
        if (is_string($items)) {
            return $items;
        }
        $type = self::PAYMENT_TYPES[(string)$a['method']] ?? self::PAYMENT_TYPES['other'];
        return $body + ['payment' => [['amount' => $amount, 'paymentType' => $type]], 'items' => $items];
    }

    /** The signed Advance Sale of a receipt; null when FRCS was never to have one; a reason while it is still waiting. */
    private function signedAdvance(int $tenantId, int $paymentId): array|string|null
    {
        $d = $this->find($tenantId, 'advance', $paymentId, 'advance', 'sale');
        if (!$d || $d['status'] === 'void') {
            return null;
        }
        if ($d['status'] !== 'signed') {
            $this->clearsByItself = $d['status'] === 'pending' || !(int)$d['needs_action'];
            return 'Sign the earlier advance first.';
        }
        return $d;
    }

    /**
     * Take what FRCS was already told in advances off the final sale, rate by rate, and refer to the last of them.
     *
     * @param array<string,mixed> $body the request for the whole sale, with its items and payment
     */
    private function lessAdvances(int $tenantId, int $invoiceId, array $body): array|string
    {
        $told = [];
        $last = null;
        foreach (AdvanceService::ofInvoice($this->conn, $tenantId, $invoiceId) as $a) {
            $d = $this->signedAdvance($tenantId, (int)$a['payment_id']);
            if (is_string($d)) {
                return $d;
            }
            if (!$d) {
                continue;
            }
            $last = $d;
            foreach ((array)(json_decode((string)$d['request_json'], true)['items'] ?? []) as $it) {
                $label = (string)($it['labels'][0] ?? '');
                $told[$label] = ($told[$label] ?? 0) + (int)round((float)$it['totalAmount'] * 100);
            }
        }
        if (!$last) {
            return $body;
        }
        foreach ($told as $label => $cents) {
            $at = array_keys(array_filter($body['items'], static fn (array $it): bool => (string)$it['labels'][0] === (string)$label));
            $totals = array_map(static fn (int $i): float => (float)$body['items'][$i]['totalAmount'], $at);
            $left = (int)round(array_sum($totals) * 100) - $cents;
            if ($left < 0) {
                return "The advances come to more than the invoice at tax label {$label}. Refund the difference first.";
            }
            foreach (self::spread($totals, $left / 100) as $k => $total) {
                $i = $at[$k];
                $body['items'][$i]['totalAmount'] = $total;
                $body['items'][$i]['unitPrice'] = round($total / $body['items'][$i]['quantity'], 2);
            }
        }
        $body['referentDocumentNumber'] = $last['sdc_invoice_number'];
        $body['referentDocumentDT'] = $last['sdc_time'];
        $due = round(array_sum(array_column($body['items'], 'totalAmount')), 2);
        $body['payment'] = $due > 0 ? \App\Support\SplitPayment::refund($body['payment'], $due)
            : [['amount' => 0.0, 'paymentType' => self::PAYMENT_TYPES['other']]];
        return $body;
    }
}
