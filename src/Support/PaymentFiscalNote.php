<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\FiscalisationService;
use mysqli;

/**
 * What a payment receipt says about FRCS. The sale was fiscalised on its invoice, so the receipt says it is not a
 * fiscal invoice and names the fiscal invoice(s) it pays. Null for a company that does not use VMS.
 */
final class PaymentFiscalNote
{
    public const TITLE = 'Payment receipt - this is not a fiscal invoice';

    /** @return array{title:string,lines:list<string>}|null */
    public static function forPayment(mysqli $conn, int $tenantId, int $paymentId): ?array
    {
        $s = $conn->prepare('SELECT i.id, i.invoice_no FROM payment_allocations a
            INNER JOIN invoice_list i ON i.id = a.invoice_id AND i.tenant_id = ?
            WHERE a.payment_id = ? ORDER BY i.invoice_date, i.id');
        if (!$s) {
            return null;
        }
        $s->bind_param('ii', $tenantId, $paymentId);
        $s->execute();
        $invoices = $s->get_result()->fetch_all(MYSQLI_ASSOC);   // read before the next query
        $fiscal = new FiscalisationService($conn);
        $on = $fiscal->enabled($tenantId);
        $applies = $on;
        $lines = [];
        // Money taken in advance has its own FRCS receipt.
        foreach ($fiscal->documents($tenantId, 'advance', $paymentId) as $d) {
            if ($d['status'] === 'void') {
                continue;
            }
            $applies = true;
            if ($d['invoice_type'] === 'advance') {
                $what = $d['transaction_type'] === 'refund' ? 'advance refund' : 'advance invoice';
                $lines[] = $d['status'] === 'signed' ? "FRCS {$what} {$d['sdc_invoice_number']}" : "FRCS {$what} not yet issued";
            }
        }
        foreach ($invoices as $inv) {
            $number = '';
            foreach ($fiscal->documents($tenantId, 'invoice', (int)$inv['id']) as $d) {
                if ($d['status'] === 'void') {
                    continue;
                }
                $applies = true;
                if (in_array($d['status'], ['signed', 'external'], true) && $d['invoice_type'] === 'normal' && $d['transaction_type'] === 'sale') {
                    $number = (string)$d['sdc_invoice_number'];
                }
            }
            if ($number !== '') {
                $lines[] = "FRCS fiscal invoice {$number} (invoice {$inv['invoice_no']})";
            } elseif ($on && $fiscal->outputProblem($tenantId, 'invoice', (int)$inv['id']) !== null) {
                $lines[] = "Invoice {$inv['invoice_no']}: FRCS fiscal invoice not yet issued";
            }
        }
        return $applies ? ['title' => self::TITLE, 'lines' => $lines] : null;
    }
}
