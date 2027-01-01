<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Features;
use mysqli;

/**
 * Signs invoices and credit notes with FRCS and keeps the record of each attempt.
 *
 * A document is 'signed' (FRCS returned a fiscal number), 'failed' (certainly not signed) or 'pending' (sent, no
 * usable answer: FRCS may have signed it). A pending document is looked up by its RequestId before anything is sent
 * again. The request is stored before it leaves, and signing never runs inside an accounting transaction.
 *
 * A document is 'external' when another system (a POS) signed the sale and sent it here with its fiscal number: the
 * ERP records that number and never signs the sale, a copy of it or a refund of it.
 */
final class FiscalisationService
{
    use FiscalModes;
    use FiscalAdvances;

    private const INVOICE_TYPES = ['normal' => 0, 'proforma' => 1, 'copy' => 2, 'training' => 3, 'advance' => 4];
    private const TRANSACTION_TYPES = ['sale' => 0, 'refund' => 1];
    public const PAYMENT_TYPES = ['other' => 0, 'cash' => 1, 'card' => 2, 'check' => 3, 'wire' => 4, 'voucher' => 5, 'mobile' => 6];
    /** Reference used for an original that was raised before fiscal signing. */
    private const PRE_FISCAL_REF = 'XXXXXXXX-XXXXXXXX-1';

    /** Minutes to wait after each failed try when FRCS could not be reached; the last one repeats for ever. */
    private const BACKOFF = [1, 5, 15, 30, 60];
    /** A document that needs fixing is still tried now and then: the fix may be a setting, not the document. */
    private const NEEDS_ACTION_MINUTES = 360;
    /** After this many unanswered tries in a row, FRCS is taken to be down and the run stops. */
    private const GIVE_UP_AFTER = 3;

    /** Test hook: replaces the network. */
    public static $transport = null;

    private bool $ratesTried = false;
    /** The user who made the sale being signed, for the cashier ID. */
    private int $maker = 0;
    /** Why the request could not be built will pass without anyone doing anything (FRCS down, the sale still queued). */
    private bool $clearsByItself = false;

    public function __construct(private readonly mysqli $conn, private readonly int $userId = 0, private readonly string $cashier = '') {}

    public function enabled(int $tenantId): bool
    {
        if (!Features::vms()) {
            return false;
        }
        $s = (new VmsSettingsService($this->conn))->get($tenantId);
        return $s !== null && (int)$s['enabled'] === 1;
    }

    /* ---------------------------------------------------------------- reading */

    /** @return list<array<string,mixed>> */
    public function documents(int $tenantId, string $sourceType, int $sourceId): array
    {
        $s = $this->conn->prepare('SELECT * FROM fiscal_documents WHERE tenant_id = ? AND source_type = ? AND source_id = ? ORDER BY id');
        if (!$s) {
            return [];
        }
        $s->bind_param('isi', $tenantId, $sourceType, $sourceId);
        $s->execute();
        return $s->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    /** Every signed receipt of an invoice and then of its credit notes, for printing. @return list<array<string,mixed>> */
    public function signedForInvoice(int $tenantId, int $invoiceId): array
    {
        $docs = $this->documents($tenantId, 'invoice', $invoiceId);
        $q = $this->conn->query('SELECT id FROM credit_notes WHERE tenant_id = ' . $tenantId . " AND note_type = 'credit' AND document_id = " . $invoiceId . ' ORDER BY id');
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $n) {
            array_push($docs, ...$this->documents($tenantId, 'credit_note', (int)$n['id']));
        }
        return array_values(array_filter($docs, static fn (array $d): bool => $d['status'] === 'signed'));
    }

    private function find(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo = 0): ?array
    {
        foreach ($this->documents($tenantId, $type, $id) as $d) {
            if ($d['invoice_type'] === $invoiceType && $d['transaction_type'] === $txType && (int)$d['copy_no'] === $copyNo) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Why the document can no longer be changed or removed, or null. Holds even when signing has since been
     * switched off: what FRCS has signed stays signed.
     */
    public function lockProblem(int $tenantId, string $sourceType, int $sourceId): ?string
    {
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            if ($d['status'] === 'signed') {
                return 'This has been signed by FRCS, so it cannot be changed or deleted. Cancel it or raise a credit note instead.';
            }
            if ($d['status'] === 'pending') {
                return 'FRCS may already have signed this. Retry fiscal signing first to find out.';
            }
            if ($d['status'] === 'external') {
                return "This sale was signed by another system ({$d['sdc_invoice_number']}), so it cannot be changed or deleted here. To refund it, use the system that signed it.";
            }
        }
        return null;
    }

    /** Set aside records of a cancelled or removed document that FRCS certainly never signed. */
    public function voidUnsigned(int $tenantId, string $sourceType, int $sourceId): void
    {
        $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'void' WHERE tenant_id = ? AND source_type = ? AND source_id = ? AND status = 'failed' AND transaction_type = IF(source_type IN ('invoice', 'advance'), 'sale', 'refund')");
        if ($s) {
            $s->bind_param('isi', $tenantId, $sourceType, $sourceId);
            $s->execute();
        }
    }

    /** Why the document may not be printed or emailed yet, or null. */
    public function outputProblem(int $tenantId, string $sourceType, int $sourceId): ?string
    {
        $enabled = $this->enabled($tenantId);
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            // A company that has switched signing off is not held back by documents FRCS never signed.
            if (($d['status'] === 'pending' || ($d['status'] === 'failed' && $enabled)) && $d['invoice_type'] === 'normal') {
                return 'This is waiting for FRCS to sign it, so it cannot be printed or emailed yet.';
            }
        }
        // An issued invoice with no signature at all (API payment, an interrupted save) is held too.
        if (!$enabled || $sourceType !== 'invoice' || !($inv = $this->invoice($tenantId, $sourceId))) {
            return null;
        }
        if ($inv['status'] === 'draft') {
            return 'A draft is not a fiscal invoice. Issue it before printing or emailing.';
        }
        $orig = $this->find($tenantId, 'invoice', $sourceId, 'normal', 'sale');
        if ($inv['status'] === 'cancelled' || ($orig && in_array($orig['status'], ['signed', 'external'], true)) || $this->beforeGoLive($tenantId, $inv)) {
            return null;
        }
        return 'This is waiting for FRCS to sign it, so it cannot be printed or emailed yet.';
    }

    /** Raised before signing was switched on: it was never a fiscal invoice and is not signed later. */
    private function beforeGoLive(int $tenantId, array $inv): bool
    {
        $at = (string)((new VmsSettingsService($this->conn))->get($tenantId)['enabled_at'] ?? '');
        return $at !== '' && (string)($inv['date_created'] ?? '') < $at;
    }

    /* ---------------------------------------------------------------- signed elsewhere */

    /**
     * Check the fiscal number (and time) an outside system sends with a sale it has already signed.
     *
     * @return array{number?:string,time?:?string,error?:string} empty when none was sent
     */
    public function externalInput(int $tenantId, mixed $number, mixed $time): array
    {
        if ($number === null || $number === '') {
            return $time === null || $time === '' ? [] : ['error' => 'fiscal_time can only be sent together with fiscal_invoice_number.'];
        }
        if (!Features::vms() || !(int)((new VmsSettingsService($this->conn))->get($tenantId)['accept_external'] ?? 0)) {
            return ['error' => 'fiscal_invoice_number is not accepted: this company has not switched on "Accept sales already signed by another system" in the FRCS VMS settings.'];
        }
        $number = is_string($number) ? strtoupper(trim($number)) : '';
        if (!preg_match('/^[A-Z0-9]{8}-[A-Z0-9]{8}-[1-9][0-9]{0,9}$/D', $number) || str_starts_with($number, 'XXXXXXXX-')) {
            return ['error' => 'fiscal_invoice_number must be an FRCS fiscal number such as 45KNFVDE-B3M3WRO0-12.'];
        }
        if ($time === null || $time === '') {
            return ['number' => $number, 'time' => null];
        }
        if (!is_string($time) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)[T ]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{1,7})?)?(Z|[+-]\d\d:?\d\d)?$/D', $time, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return ['error' => 'fiscal_time must be a date and time such as 2026-03-10T10:00:00+12:00.'];
        }
        return ['number' => $number, 'time' => $time];
    }

    /**
     * Save a sale that was signed elsewhere. $write inserts or releases the invoice and returns its id (0 when it
     * could not). It runs in one transaction with the fiscal record, so the queue never sees the sale without it and
     * signs it a second time. One request at a time per company, so a number is taken only once.
     *
     * @param callable():int $write
     * @return array{id?:int,used_by?:int,failed?:bool}
     */
    public function recordExternal(int $tenantId, string $number, ?string $time, callable $write): array
    {
        $lock = $this->conn->real_escape_string('fiscalext:' . substr(md5((string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '')), 0, 8) . ":{$tenantId}");
        $got = $this->conn->query("SELECT GET_LOCK('{$lock}', 20)");
        if (!$got || (int)$got->fetch_row()[0] !== 1) {
            return ['failed' => true];
        }
        try {
            $s = $this->conn->prepare('SELECT source_type, source_id FROM fiscal_documents WHERE tenant_id = ? AND sdc_invoice_number = ? LIMIT 1');
            $s->bind_param('is', $tenantId, $number);
            $s->execute();
            if ($used = $s->get_result()->fetch_assoc()) {
                return ['used_by' => $used['source_type'] === 'invoice' ? (int)$used['source_id'] : 0];
            }
            $this->conn->begin_transaction();
            $done = false;
            try {
                $id = $write();
                if ($id > 0) {
                    $rid = bin2hex(random_bytes(16));
                    $uid = $this->userId ?: null;
                    $r = $this->conn->prepare("INSERT INTO fiscal_documents (tenant_id, source_type, source_id, request_id, status, sdc_invoice_number, sdc_time, total, created_by)
                        SELECT tenant_id, 'invoice', id, ?, 'external', ?, ?, total, ? FROM invoice_list WHERE id = ? AND tenant_id = ?");
                    $r->bind_param('sssiii', $rid, $number, $time, $uid, $id, $tenantId);
                    $done = $r->execute() && $r->affected_rows === 1 && $this->conn->commit();
                }
            } finally {
                if (!$done) {
                    $this->conn->rollback();
                }
            }
            return $done ? ['id' => $id] : ['failed' => true];
        } finally {
            $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    /**
     * The fiscal numbers of the listed invoices that were signed elsewhere.
     *
     * @param list<int> $invoiceIds
     * @return array<int,string>
     */
    public function externalNumbers(int $tenantId, array $invoiceIds): array
    {
        if (!$invoiceIds) {
            return [];
        }
        $q = $this->conn->query("SELECT source_id, sdc_invoice_number FROM fiscal_documents WHERE tenant_id = {$tenantId} AND status = 'external' AND source_type = 'invoice'
            AND source_id IN (" . implode(',', array_map('intval', $invoiceIds)) . ')');
        return array_map('strval', array_column($q ? $q->fetch_all(MYSQLI_ASSOC) : [], 'sdc_invoice_number', 'source_id'));
    }

    /** The answer for a refund of a sale signed elsewhere: nothing is recorded or sent. */
    private static function refundElsewhere(array $sale): array
    {
        return ['status' => 'external', 'sdc_invoice_number' => $sale['sdc_invoice_number'],
            'error_message' => "The ERP does not sign a refund for this sale, because another system signed it. Refund {$sale['sdc_invoice_number']} in that system."];
    }

    /* ---------------------------------------------------------------- signing */

    /** Sign an issued invoice (a normal sale). Returns the fiscal record, or null when there is nothing to sign. */
    public function signInvoice(int $tenantId, int $invoiceId, bool $issuing = false): ?array
    {
        $existing = $this->find($tenantId, 'invoice', $invoiceId, 'normal', 'sale');
        if ($existing && in_array($existing['status'], ['signed', 'external'], true)) {
            return $existing;
        }
        if (!$this->enabled($tenantId)) {
            return null;
        }
        $inv = $this->invoice($tenantId, $invoiceId);
        if (!$inv || in_array($inv['status'], ['draft', 'cancelled'], true) || (!$existing && !$issuing && $this->beforeGoLive($tenantId, $inv))) {
            return null;
        }
        return $this->sign($tenantId, 'invoice', $invoiceId, 'normal', 'sale', 0, fn () => $this->invoiceRequest($tenantId, $inv));
    }

    /** The fiscal refund for a cancelled invoice. Null when the invoice was never signed; 'external' when it must be made elsewhere. */
    public function refundInvoice(int $tenantId, int $invoiceId): ?array
    {
        $orig = $this->find($tenantId, 'invoice', $invoiceId, 'normal', 'sale');
        if ($orig && $orig['status'] === 'external') {
            return self::refundElsewhere($orig);
        }
        if (!$orig || $orig['status'] !== 'signed') {
            return null;
        }
        return $this->sign($tenantId, 'invoice', $invoiceId, 'normal', 'refund', 0, fn () => $this->cancellation($orig, 'refund'));
    }

    /**
     * The fiscal sale that cancels a voided credit note's signed refund. Null when the refund was never signed.
     */
    public function cancelCreditNote(int $tenantId, int $noteId): ?array
    {
        $orig = $this->find($tenantId, 'credit_note', $noteId, 'normal', 'refund');
        if (!$orig || $orig['status'] !== 'signed') {
            return null;
        }
        return $this->sign($tenantId, 'credit_note', $noteId, 'normal', 'sale', 0, fn () => $this->cancellation($orig, 'sale'));
    }

    /**
     * A fiscal copy of a signed sale or refund (a reprint given as a new document).
     */
    public function copy(int $tenantId, string $sourceType, int $sourceId): ?array
    {
        $orig = null;
        $copies = 0;
        foreach ($this->documents($tenantId, $sourceType, $sourceId) as $d) {
            if (in_array($d['invoice_type'], ['normal', 'advance'], true) && $d['status'] === 'signed') {
                $orig = $d;
            }
            if ($d['invoice_type'] === 'copy') {
                $copies = max($copies, (int)$d['copy_no']);
                if ($d['status'] !== 'signed' && $d['status'] !== 'void') {
                    return $this->retry($tenantId, (int)$d['id']);
                }
            }
        }
        if (!$orig || !$this->enabled($tenantId)) {
            return null;
        }
        return $this->sign($tenantId, $sourceType, $sourceId, 'copy', $orig['transaction_type'], $copies + 1, fn () => $this->mirror($orig, 'copy', $orig['transaction_type']));
    }

    /** The fiscal refund for a customer credit note. */
    public function signCreditNote(int $tenantId, int $noteId): ?array
    {
        $existing = $this->find($tenantId, 'credit_note', $noteId, 'normal', 'refund');
        if ($existing && $existing['status'] === 'signed') {
            return $existing;
        }
        $q = $this->conn->query('SELECT document_id FROM credit_notes WHERE id = ' . $noteId . ' AND tenant_id = ' . $tenantId . " AND note_type = 'credit' AND status = 'issued'");
        $sold = $this->find($tenantId, 'invoice', (int)($q ? ($q->fetch_row()[0] ?? 0) : 0), 'normal', 'sale');
        if ($sold && $sold['status'] === 'external') {
            return self::refundElsewhere($sold);
        }
        if (!$this->enabled($tenantId)) {
            if (!$sold || $sold['status'] !== 'signed') {
                return null;
            }
            $doc = $existing ?: $this->open($tenantId, 'credit_note', $noteId, 'normal', 'refund', 0);
            return $doc ? $this->record((int)$doc['id'], 'failed', 'Fiscal signing was off when this credit note was raised.') : null;
        }
        $s = $this->conn->prepare("SELECT * FROM credit_notes WHERE id = ? AND tenant_id = ? AND note_type = 'credit' AND status = 'issued'");
        $s->bind_param('ii', $noteId, $tenantId);
        $s->execute();
        $note = $s->get_result()->fetch_assoc();
        if (!$note) {
            return null;
        }
        return $this->sign($tenantId, 'credit_note', $noteId, 'normal', 'refund', 0, fn () => $this->creditNoteRequest($tenantId, $note));
    }

    /** Try an unsigned record again. */
    public function retry(int $tenantId, int $documentId): ?array
    {
        $s = $this->conn->prepare('SELECT * FROM fiscal_documents WHERE id = ? AND tenant_id = ?');
        $s->bind_param('ii', $documentId, $tenantId);
        $s->execute();
        $d = $s->get_result()->fetch_assoc();
        if (!$d || in_array($d['status'], ['signed', 'void', 'external'], true) || ($d['status'] !== 'pending' && !$this->enabled($tenantId))) {
            return $d ?: null;
        }
        $id = (int)$d['source_id'];
        if ($abandoned = $this->abandonProforma($tenantId, $d)) {
            return $abandoned;
        }
        $build = function () use ($tenantId, $d, $id) {
            if (in_array($d['invoice_type'], ['proforma', 'training'], true)) {
                return $this->modeRequest($tenantId, $d);
            }
            if ($d['invoice_type'] === 'normal' && $d['source_type'] === 'invoice' && $d['transaction_type'] === 'sale') {
                $inv = $this->invoice($tenantId, $id);
                return $inv && !in_array($inv['status'], ['draft', 'cancelled'], true) ? $this->invoiceRequest($tenantId, $inv) : 'This invoice is no longer issued.';
            }
            if ($d['source_type'] === 'credit_note' && $d['invoice_type'] === 'normal' && $d['transaction_type'] === 'refund') {
                $q = $this->conn->query('SELECT * FROM credit_notes WHERE id = ' . $id . ' AND tenant_id = ' . $tenantId . " AND status = 'issued'");
                $note = $q ? $q->fetch_assoc() : null;
                return $note ? $this->creditNoteRequest($tenantId, $note) : 'This credit note is no longer issued.';
            }
            if ($d['invoice_type'] === 'advance') {
                $a = AdvanceService::one($this->conn, $tenantId, $id);
                if ($d['transaction_type'] === 'sale') {
                    return $a && $a['status'] !== 'cancelled' ? $this->advanceRequest($tenantId, $a) : 'This advance has been refunded.';
                }
                $sale = $this->find($tenantId, 'advance', $id, 'advance', 'sale');
                return $a && $sale && $sale['status'] === 'signed' ? $this->advanceRefundRequest($a, $sale) : 'The original has not been signed.';
            }
            // Refunds of cancellations and copies repeat what was signed before.
            $orig = null;
            foreach ($this->documents($tenantId, $d['source_type'], $id) as $o) {
                // A copy repeats the sale or the refund it is a copy of; a cancellation refund repeats the sale.
                if (in_array($o['invoice_type'], ['normal', 'advance'], true) && $o['status'] === 'signed' && ($d['invoice_type'] !== 'copy' || $o['transaction_type'] === $d['transaction_type'])) {
                    $orig = $o;
                }
            }
            if (!$orig) {
                return 'The original has not been signed.';
            }
            return $d['invoice_type'] === 'normal' ? $this->cancellation($orig, $d['transaction_type']) : $this->mirror($orig, $d['invoice_type'], $d['transaction_type']);
        };
        return $this->sign($tenantId, $d['source_type'], $id, $d['invoice_type'], $d['transaction_type'], (int)$d['copy_no'], $build);
    }

    /** Retry everything unsigned for a company. @return array{signed:int,left:int} */
    public function retryPending(int $tenantId, int $limit = 50, ?int $deadline = null): array
    {
        $out = ['signed' => 0, 'left' => 0];
        if (!$this->enabled($tenantId)) {
            return $out;
        }
        $q = $this->conn->query('SELECT id FROM fiscal_documents WHERE tenant_id = ' . $tenantId
            . " AND status IN ('failed','pending') AND (next_retry_at IS NULL OR next_retry_at <= NOW()) ORDER BY last_tried_at, id LIMIT " . $limit);
        $retry = $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
        // Issued invoices that never got as far as a record.
        $s = $this->conn->prepare("SELECT i.id FROM invoice_list i JOIN vms_settings v ON v.tenant_id = i.tenant_id
            WHERE i.tenant_id = ? AND i.status NOT IN ('draft','cancelled') AND i.date_created >= v.enabled_at
              AND COALESCE(i.date_updated, i.date_created) <= NOW() - INTERVAL 2 MINUTE
              AND NOT EXISTS (SELECT 1 FROM fiscal_documents f WHERE f.tenant_id = i.tenant_id AND f.source_type = 'invoice' AND f.source_id = i.id)
            ORDER BY i.id LIMIT ?");
        $s->bind_param('ii', $tenantId, $limit);
        $s->execute();
        $work = [];
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $work[] = ['invoice', (int)$r['id']];
        }
        foreach ($retry as $r) {
            $work[] = ['record', (int)$r['id']];
        }
        $unanswered = 0;
        foreach ($work as [$kind, $id]) {
            if ($unanswered >= self::GIVE_UP_AFTER || ($deadline !== null && time() >= $deadline)) {
                break;
            }
            $d = $kind === 'invoice' ? $this->signInvoice($tenantId, $id) : $this->retry($tenantId, $id);
            $signed = ($d['status'] ?? '') === 'signed';
            $out[$signed ? 'signed' : 'left']++;
            $unanswered = !$signed && $d && !(int)($d['needs_action'] ?? 0) ? $unanswered + 1 : 0;
        }
        return $out;
    }

    /** How many unsigned documents are due to be tried now. */
    public function dueCount(int $tenantId): int
    {
        $q = $this->conn->query('SELECT COUNT(*) FROM fiscal_documents WHERE tenant_id = ' . $tenantId
            . " AND status IN ('failed','pending') AND (next_retry_at IS NULL OR next_retry_at <= NOW())");
        return $q ? (int)$q->fetch_row()[0] : 0;
    }

    /** Try everything waiting again at the next run, for example after the connection settings change. */
    public function makeDue(int $tenantId): void
    {
        $this->conn->query('UPDATE fiscal_documents SET next_retry_at = NULL, retry_count = 0 WHERE tenant_id = ' . $tenantId . " AND status IN ('failed','pending')");
    }

    /**
     * The FRCS state shown for each invoice in a list: signed, refunded, queued (will be retried by itself), action
     * (someone has to fix something), external (signed by another system) or '' (no fiscal receipt applies). Credit
     * notes count towards their invoice.
     *
     * @param list<array<string,mixed>> $invoices rows of invoice_list
     * @return array<int,string>
     */
    public function invoiceStates(int $tenantId, array $invoices): array
    {
        $ids = array_map(static fn (array $r): int => (int)$r['id'], $invoices);
        if (!$ids) {
            return [];
        }
        $in = implode(',', $ids);
        $q = $this->conn->query("SELECT IF(f.source_type = 'invoice', f.source_id, c.document_id) AS invoice_id, f.source_type, f.invoice_type, f.transaction_type, f.status, f.needs_action, f.total
            FROM fiscal_documents f
            LEFT JOIN credit_notes c ON f.source_type = 'credit_note' AND c.id = f.source_id AND c.tenant_id = f.tenant_id
            WHERE f.tenant_id = {$tenantId} AND f.status <> 'void'
              AND ((f.source_type = 'invoice' AND f.source_id IN ({$in})) OR (f.source_type = 'credit_note' AND c.document_id IN ({$in})))");
        $docs = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $d) {
            $docs[(int)$d['invoice_id']][] = $d;
        }
        $on = $this->enabled($tenantId);
        $out = [];
        foreach ($invoices as $inv) {
            $id = (int)$inv['id'];
            $state = '';
            $waiting = null;
            $sold = $back = 0.0;
            foreach ($docs[$id] ?? [] as $d) {
                if ($d['status'] === 'external') {
                    $state = 'external';
                } elseif ($d['status'] === 'signed') {
                    if ($d['invoice_type'] === 'normal') {
                        $state = 'signed';
                        if ($d['transaction_type'] === 'refund') {
                            $back += abs((float)$d['total']);
                        } elseif ($d['source_type'] === 'credit_note') {
                            $back -= abs((float)$d['total']);   // a cancelled refund
                        } else {
                            $sold += abs((float)$d['total']);
                        }
                    }
                } elseif ($d['invoice_type'] === 'normal' && ($on || $d['status'] === 'pending')) {
                    $waiting = (int)$d['needs_action'] || $waiting === 'action' ? 'action' : 'queued';
                }
            }
            if ($waiting === null && !isset($docs[$id]) && $on && !in_array($inv['status'], ['draft', 'cancelled'], true) && !$this->beforeGoLive($tenantId, $inv)) {
                $waiting = 'queued';
            }
            if ($back > 0.005) {
                $state = $sold > 0 && $back < $sold - 0.02 ? 'part' : 'refunded';
            }
            $out[$id] = $waiting ?? $state;
        }
        return $out;
    }

    /** SQL on invoice_list i for the list's FRCS filter; '' for an unknown value. */
    public static function stateFilterSql(string $state): string
    {
        // Two lookups, each on an index: an OR across the join would read every fiscal record for every invoice.
        $doc = static fn (string $extra): string => "(EXISTS (SELECT 1 FROM fiscal_documents f WHERE f.tenant_id = i.tenant_id AND f.source_type = 'invoice' AND f.source_id = i.id AND f.invoice_type = 'normal' AND {$extra})
            OR EXISTS (SELECT 1 FROM credit_notes c JOIN fiscal_documents f ON f.tenant_id = c.tenant_id AND f.source_type = 'credit_note' AND f.source_id = c.id
                WHERE c.tenant_id = i.tenant_id AND c.note_type = 'credit' AND c.document_id = i.id AND f.invoice_type = 'normal' AND {$extra}))";
        $unrecorded = "(i.status NOT IN ('draft','cancelled') AND i.date_created >= (SELECT v.enabled_at FROM vms_settings v WHERE v.tenant_id = i.tenant_id AND v.enabled = 1)
            AND NOT EXISTS (SELECT 1 FROM fiscal_documents f WHERE f.tenant_id = i.tenant_id AND f.source_type = 'invoice' AND f.source_id = i.id))";
        return match ($state) {
            'signed' => ' AND ' . $doc("f.status = 'signed'") . ' AND NOT ' . $doc("f.status IN ('failed','pending')"),
            'queued' => ' AND (' . $doc("f.status IN ('failed','pending') AND f.needs_action = 0") . " OR {$unrecorded})",
            'action' => ' AND ' . $doc("f.status IN ('failed','pending') AND f.needs_action = 1"),
            'external' => ' AND ' . $doc("f.status = 'external'"),
            default  => '',
        };
    }

    /**
     * @param callable():(array|string) $build the request body, or why it cannot be built
     */
    private function sign(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo, callable $build): ?array
    {
        $lock = $this->conn->real_escape_string('fiscal:' . substr(md5((string)($this->conn->query('SELECT DATABASE()')->fetch_row()[0] ?? '')), 0, 8) . ":{$tenantId}:{$type}:{$id}");
        $got = $this->conn->query("SELECT GET_LOCK('{$lock}', 45)");
        if (!$got || (int)$got->fetch_row()[0] !== 1) {
            return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
        }
        try {
            $this->ratesTried = false;
            $this->clearsByItself = false;
            $doc = $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo)
                ?? $this->open($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
            if (!$doc || in_array($doc['status'], ['signed', 'void', 'external'], true)) {
                return $doc;
            }
            $docId = (int)$doc['id'];
            $this->maker = $this->makerOf($tenantId, $type, $id, $doc);
            $this->conn->query('UPDATE fiscal_documents SET last_tried_at = NOW() WHERE id = ' . $docId);
            // A suspended or deleted company sends nothing. What it issues stays held until it is signed.
            $gone = $this->conn->query('SELECT 1 FROM tenants WHERE id = ' . $tenantId . ' AND (delete_flag <> 0 OR status <> 1)');
            if ($gone && $gone->num_rows > 0) {
                return $this->record($docId, $doc['status'], 'This company is suspended, so nothing is sent to FRCS for it.', true);
            }
            $env = (string)((new VmsSettingsService($this->conn))->get($tenantId)['environment'] ?? '');
            if ($doc['status'] === 'pending' && $doc['environment'] !== '' && $doc['environment'] !== $env) {
                return $this->record($docId, 'pending', "This was sent to the FRCS {$doc['environment']} environment. Switch back to it to find out what happened.", true);
            }
            $client = (new VmsSettingsService($this->conn))->client($tenantId, self::$transport);
            if (is_string($client)) {
                return $this->record($docId, $doc['status'], $client, true);
            }
            // Sent before without an answer: ask FRCS what happened rather than signing twice.
            if ($doc['status'] === 'pending') {
                $found = $client->lookup($doc['request_id']);
                if (!$found['ok']) {
                    return $this->record($docId, 'pending', $found['message'], self::needsAction($found));
                }
                if (!empty($found['data']['invoiceNumber'])) {
                    return $this->succeed($docId, $found['data']);
                }
                if (!empty($found['data'])) {
                    return $this->record($docId, 'pending', 'FRCS answered the lookup without an invoice number.');
                }
                if (!$this->enabled($tenantId)) {
                    return $this->record($docId, 'failed', 'FRCS has no record of this request.');
                }
                $body = json_decode((string)$doc['request_json'], true);   // the very same request goes again
            } else {
                $body = $build();
            }
            if (!is_array($body)) {
                return $this->record($docId, 'failed', is_string($body) ? $body : 'The request could not be built.', !$this->willClearByItself());
            }
            $json = (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'pending', request_json = ?, environment = ?, attempts = attempts + 1, error_message = NULL WHERE id = ?");
            $s->bind_param('ssi', $json, $env, $docId);
            if (!$s->execute()) {
                return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
            }
            $res = $client->createInvoice($body, $doc['request_id']);
            if ($res['ok']) {
                return $this->succeed($docId, $res['data']);
            }
            if (str_contains($res['message'], '2310')) {   // invalid tax label: the rates held are out of date
                $this->conn->query('UPDATE vms_settings SET tax_rates_at = NULL WHERE tenant_id = ' . $tenantId);
            }
            return $this->record($docId, $res['uncertain'] ? 'pending' : 'failed', $res['message'], !$res['uncertain'] && self::needsAction($res));
        } finally {
            $this->conn->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    private function open(int $tenantId, string $type, int $id, string $invoiceType, string $txType, int $copyNo): ?array
    {
        $rid = bin2hex(random_bytes(16));
        $uid = $this->userId ?: null;
        $s = $this->conn->prepare('INSERT INTO fiscal_documents (tenant_id, source_type, source_id, invoice_type, transaction_type, copy_no, request_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('isissisi', $tenantId, $type, $id, $invoiceType, $txType, $copyNo, $rid, $uid);
        $s->execute();
        return $this->find($tenantId, $type, $id, $invoiceType, $txType, $copyNo);
    }

    private function willClearByItself(): bool
    {
        return $this->clearsByItself;
    }

    /** Unreachable, busy or broken at FRCS's end clears by itself; anything FRCS refused does not. */
    private static function needsAction(array $result): bool
    {
        $status = (int)($result['status'] ?? 0);
        return !($status === 0 || $status === 408 || $status === 429 || $status >= 500 || ($status >= 200 && $status < 300));
    }

    private function record(int $docId, string $status, string $message, bool $needsAction = false): ?array
    {
        $message = mb_substr($message, 0, 1000);
        $tried = (int)($this->byId($docId)['retry_count'] ?? 0);
        $wait = $needsAction ? self::NEEDS_ACTION_MINUTES : self::BACKOFF[min($tried, count(self::BACKOFF) - 1)];
        $flag = $needsAction ? 1 : 0;
        $s = $this->conn->prepare('UPDATE fiscal_documents SET status = ?, error_message = ?, needs_action = ?, retry_count = retry_count + 1, next_retry_at = NOW() + INTERVAL ? MINUTE WHERE id = ?');
        $s->bind_param('ssiii', $status, $message, $flag, $wait, $docId);
        $s->execute();
        return $this->byId($docId);
    }

    private function succeed(int $docId, array $data): ?array
    {
        $no = (string)$data['invoiceNumber'];
        $time = (string)($data['sdcDateTime'] ?? '');
        $total = (float)($data['totalAmount'] ?? 0);
        $json = (string)json_encode($data, JSON_UNESCAPED_UNICODE);
        $s = $this->conn->prepare("UPDATE fiscal_documents SET status = 'signed', sdc_invoice_number = ?, sdc_time = ?, total = ?, response_json = ?, error_message = NULL, needs_action = 0, next_retry_at = NULL WHERE id = ?");
        $s->bind_param('ssdsi', $no, $time, $total, $json, $docId);
        $s->execute();
        $d = $this->byId($docId);
        if ($d && $d['source_type'] === 'invoice' && $d['transaction_type'] === 'sale') {
            // Credit notes waiting for this sale can go now.
            $t = (int)$d['tenant_id'];
            $this->conn->query("UPDATE fiscal_documents SET next_retry_at = NULL, needs_action = 0, retry_count = 0 WHERE tenant_id = {$t} AND status = 'failed' AND source_type = 'credit_note'
                AND source_id IN (SELECT id FROM credit_notes WHERE tenant_id = {$t} AND document_id = " . (int)$d['source_id'] . ')');
        }
        return $d;
    }

    private function byId(int $docId): ?array
    {
        $q = $this->conn->query('SELECT * FROM fiscal_documents WHERE id = ' . $docId);
        return $q ? ($q->fetch_assoc() ?: null) : null;
    }

    /* ---------------------------------------------------------------- requests */

    private function invoice(int $tenantId, int $invoiceId): ?array
    {
        $s = $this->conn->prepare('SELECT i.*, p.tin AS party_tin FROM invoice_list i LEFT JOIN party_list p ON p.id = i.party_id AND p.tenant_id = i.tenant_id WHERE i.id = ? AND i.tenant_id = ?');
        $s->bind_param('ii', $invoiceId, $tenantId);
        $s->execute();
        return $s->get_result()->fetch_assoc() ?: null;
    }

    /** A cashier ID that belongs to one user, then the name. ID 0 is a sale no user made (the API). */
    private function cashierName(int $tenantId): string
    {
        $id = $this->maker ?: $this->userId ?: (int)($_SESSION['userdata']['id'] ?? 0);
        $name = '';
        if ($id > 0) {
            $q = $this->conn->query("SELECT TRIM(CONCAT_WS(' ', firstname, lastname)) FROM users WHERE id = " . $id);
            $name = trim((string)($q ? ($q->fetch_row()[0] ?? '') : ''));
        }
        if ($name === '') {
            $name = trim($this->cashier);
        }
        if ($name === '') {
            $q = $this->conn->query('SELECT name FROM tenants WHERE id = ' . $tenantId);
            $name = trim((string)($q ? ($q->fetch_row()[0] ?? '') : ''));
        }
        return mb_substr(trim('ID ' . $id . ' ' . $name), 0, 50);
    }

    /** Who raised the invoice or credit note, whoever is signing it now. */
    private function makerOf(int $tenantId, string $type, int $id, array $doc): int
    {
        $table = ['invoice' => 'invoice_list', 'credit_note' => 'credit_notes'][$type] ?? '';
        if ($table !== '' && $doc['invoice_type'] === 'normal' && $doc['transaction_type'] === ($type === 'invoice' ? 'sale' : 'refund')) {
            $q = $this->conn->query("SELECT created_by FROM {$table} WHERE id = {$id} AND tenant_id = {$tenantId}");
            if ($q && ($by = (int)($q->fetch_row()[0] ?? 0)) > 0) {
                return $by;
            }
        }
        return (int)($doc['created_by'] ?? 0);
    }

    /**
     * Upon operation start the POS and V-SDC authenticate each other: once per sign-in and company, and again
     * five minutes after a failure.
     *
     * @param array<string,mixed> $session
     * @return array{ran:bool,ok:bool,message:string}
     */
    public function startupCheck(int $tenantId, array &$session): array
    {
        if (!$this->enabled($tenantId)) {
            return ['ran' => false, 'ok' => true, 'message' => ''];
        }
        $last = $session['vms_startup'][$tenantId] ?? null;
        if ($last && ($last['ok'] || time() - $last['at'] < 300)) {
            return ['ran' => false, 'ok' => $last['ok'], 'message' => $last['message']];
        }
        $why = $this->refreshTaxRates($tenantId);
        $session['vms_startup'][$tenantId] = ['ok' => $why === null, 'message' => (string)$why, 'at' => time()];
        return ['ran' => true, 'ok' => $why === null, 'message' => (string)$why];
    }

    private function base(int $tenantId, string $invoiceNo, ?string $tin, ?string $costCenter = null): array|string
    {
        $body = [
            'dateAndTimeOfIssue' => date('c'),
            'cashier'            => $this->cashierName($tenantId),
            'invoiceType'        => self::INVOICE_TYPES['normal'],
            'transactionType'    => self::TRANSACTION_TYPES['sale'],
            // Once accredited this is the POS number; the ERP's own number until then.
            'invoiceNumber'      => mb_substr(VmsSettingsService::posNumber((string)((new VmsSettingsService($this->conn))->get($tenantId)['pos_number'] ?? ''), $invoiceNo), 0, 60),
        ];
        $tin = trim((string)$tin);
        if ($tin !== '') {
            if (mb_strlen($tin) > 20) {
                return 'The customer TIN is longer than 20 characters.';
            }
            $body['buyerId'] = $tin;
        }
        $costCenter = trim((string)$costCenter);
        if ($costCenter !== '') {
            if ($tin === '') {
                return 'A buyer cost centre needs the buyer TIN as well.';
            }
            $body['buyerCostCenterId'] = mb_substr($costCenter, 0, 50);
        }
        return $body;
    }

    /**
     * Gross line totals that add up exactly to $target: a whole-document discount (or a currency conversion) is
     * spread across the lines in proportion, in cents, the spare cents going to the largest remainders. A free line
     * stays free.
     *
     * @param list<float> $gross @return list<float>
     */
    public static function spread(array $gross, float $target): array
    {
        $sum = array_sum($gross);
        $cents = (int)round($target * 100);
        $out = $rest = [];
        foreach ($gross as $i => $g) {
            $exact = $sum > 0 ? $g / $sum * $cents : 0.0;
            $out[$i] = (int)floor($exact + 1e-6);
            if ($g > 0) {
                $rest[$i] = $exact - $out[$i];
            }
        }
        arsort($rest);
        $spare = $cents - array_sum($out);
        foreach (array_keys($rest) as $i) {
            if ($spare-- <= 0) {
                break;
            }
            $out[$i]++;
        }
        return array_map(fn ($c) => $c / 100, $out);
    }

    /** @param list<array{name:string,qty:float,gross:float,rate:float,label?:string,gtin?:string}> $lines */
    private function items(int $tenantId, array $lines, float $target): array|string
    {
        if (!$lines) {
            return 'There are no lines to sign.';
        }
        $totals = self::spread(array_column($lines, 'gross'), round($target, 2));
        if (abs(array_sum($totals) - $target) > 0.005) {
            return 'The line totals cannot be made to match the document total.';
        }
        $items = [];
        foreach ($lines as $i => $l) {
            $qty = round($l['qty'], 3);
            if ($qty < 0.001) {
                return "Line " . ($i + 1) . ': the quantity must be at least 0.001.';
            }
            $label = $this->labelForRate($tenantId, $l['rate'], (string)($l['label'] ?? ''));
            if (is_array($label)) {
                return $label['error'];
            }
            $items[] = [
                'name'        => mb_substr($l['name'] !== '' ? $l['name'] : 'Item', 0, 2048),
                'quantity'    => $qty,
                'unitPrice'   => round($totals[$i] / $qty, 2),
                'totalAmount' => $totals[$i],
                'labels'      => [$label],
            ] + (preg_match('/^\d{8,14}$/D', (string)($l['gtin'] ?? '')) ? ['gtin' => (string)$l['gtin']] : []);
        }
        return $items;
    }

    private function invoiceRequest(int $tenantId, array $inv): array|string
    {
        $body = $this->base($tenantId, (string)$inv['invoice_no'], ($inv['buyer_tin'] ?? '') ?: ($inv['party_tin'] ?? ''), $inv['buyer_cost_center'] ?? '');
        if (is_string($body)) {
            return $body;
        }
        $q = $this->conn->query('SELECT i.item_name, i.qty, i.tax_rate, i.tax_label, i.amount, p.barcode FROM invoice_items i
            LEFT JOIN product_list p ON p.id = i.product_id AND p.tenant_id = ' . $tenantId . ' WHERE i.invoice_id = ' . (int)$inv['id'] . ' ORDER BY i.id');
        $untaxed = (float)$inv['tax_amount'] == 0.0;   // "No tax" invoices keep the line's rate but charge none
        $lines = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $r) {
            $lines[] = ['name' => (string)$r['item_name'], 'qty' => (float)$r['qty'], 'gross' => (float)$r['amount'],
                'rate' => $untaxed ? 0.0 : (float)$r['tax_rate'], 'label' => (string)$r['tax_label'], 'gtin' => (string)($r['barcode'] ?? '')];
        }
        // The lines must really come to the invoice total: a different total is never scaled into place.
        $rateFx = !empty($inv['currency']) ? (float)$inv['fx_rate'] : 1.0;
        $docTotal = !empty($inv['currency']) ? (float)$inv['total_fc'] : (float)$inv['total'];
        $discount = $rateFx > 0 ? (float)$inv['discount'] / $rateFx : 0.0;
        if ($lines && abs(array_sum(array_column($lines, 'gross')) - $discount - $docTotal) > max(!empty($inv['currency']) ? 0.05 : 0.02, 0.006 * count($lines))) {
            return 'The invoice total does not match its lines, so it cannot be signed.';
        }
        // invoice_list.total is in the company currency even when the lines are in another one.
        $items = $this->items($tenantId, $lines, (float)$inv['total']);
        if (is_string($items)) {
            return $items;
        }
        // Raised from a quote with a fiscal pro forma: the sale refers to it.
        if ($pro = $this->proformaFor($tenantId, $inv)) {
            $body['referentDocumentNumber'] = $pro['sdc_invoice_number'];
            $body['referentDocumentDT'] = $pro['sdc_time'];
        }
        $payment = \App\Support\SplitPayment::forInvoice($inv);
        return is_string($payment) ? $payment : $this->lessAdvances($tenantId, (int)$inv['id'], $body + ['payment' => $payment, 'items' => $items]);
    }

    private function creditNoteRequest(int $tenantId, array $note): array|string
    {
        $inv = $this->invoice($tenantId, (int)$note['document_id']);
        if (!$inv) {
            return 'The invoice for this credit note was not found.';
        }
        $orig = $this->find($tenantId, 'invoice', (int)$inv['id'], 'normal', 'sale');
        if ($orig && $orig['status'] === 'external') {
            return self::refundElsewhere($orig)['error_message'];
        }
        if ($orig && $orig['status'] !== 'signed') {
            $this->clearsByItself = $orig['status'] === 'pending' || !(int)$orig['needs_action'];
            return 'Sign the original invoice first.';
        }
        $body = $this->base($tenantId, (string)$note['note_no'], ($inv['buyer_tin'] ?? '') ?: ($inv['party_tin'] ?? ''), $inv['buyer_cost_center'] ?? '');
        if (is_string($body)) {
            return $body;
        }
        $body['transactionType'] = self::TRANSACTION_TYPES['refund'];
        $body['referentDocumentNumber'] = $orig['sdc_invoice_number'] ?? self::PRE_FISCAL_REF;
        if ($orig && $orig['sdc_time'] !== '') {
            $body['referentDocumentDT'] = $orig['sdc_time'];
        }
        // Credit at the same labels the sale was signed with, where its rate points to one label.
        $sold = [];
        $rates = $this->taxRates($tenantId);
        foreach ((array)(json_decode((string)($orig['request_json'] ?? ''), true)['items'] ?? []) as $it) {
            $label = (string)($it['labels'][0] ?? '');
            if (isset($rates[$label])) {
                $sold[number_format($rates[$label]['rate'], 2)][$label] = true;
            }
        }
        $pick = fn (float $r): string => count($sold[number_format($r, 2)] ?? []) === 1 ? (string)array_key_first($sold[number_format($r, 2)]) : '';
        // A line that names no product takes the barcode signed on the sale for the same item name.
        $soldGtin = array_column((array)(json_decode((string)($orig['request_json'] ?? ''), true)['items'] ?? []), 'gtin', 'name');
        $q = $this->conn->query('SELECT l.description, l.qty, l.net, l.tax, l.tax_rate, p.barcode FROM credit_note_lines l
            LEFT JOIN product_list p ON p.id = l.product_id AND p.tenant_id = ' . $tenantId . ' WHERE l.note_id = ' . (int)$note['id'] . ' ORDER BY l.id');
        $lines = [];
        foreach ($q ? $q->fetch_all(MYSQLI_ASSOC) : [] as $r) {
            $lines[] = ['name' => (string)$r['description'], 'qty' => (float)$r['qty'], 'gross' => (float)$r['net'] + (float)$r['tax'], 'rate' => (float)$r['tax_rate'], 'label' => $pick((float)$r['tax_rate']),
                'gtin' => (string)($r['barcode'] ?? $soldGtin[$r['description']] ?? '')];
        }
        if (!$lines) {
            $net = (float)$note['subtotal'];
            $rate = $net > 0 ? round((float)$note['tax_amount'] / $net * 100, 2) : 0.0;
            $lines[] = ['name' => (string)$note['reason'], 'qty' => 1.0, 'gross' => (float)$note['total'], 'rate' => $rate, 'label' => $pick($rate)];
        }
        $items = $this->items($tenantId, $lines, (float)$note['total']);
        if (is_string($items)) {
            return $items;
        }
        // The refund goes back by the methods signed on the sale (or, raised before fiscal signing, recorded on the invoice).
        $soldBy = (array)(json_decode((string)($orig['request_json'] ?? ''), true)['payment'] ?? []);
        if (!$soldBy) {
            $soldBy = \App\Support\SplitPayment::forInvoice($inv);
            $soldBy = is_string($soldBy) ? [] : $soldBy;
        }
        $payment = $soldBy ? \App\Support\SplitPayment::refund($soldBy, (float)$note['total'])
            : [['amount' => round((float)$note['total'], 2), 'paymentType' => self::PAYMENT_TYPES['other']]];
        return $body + ['payment' => $payment, 'items' => $items];
    }

    /** A copy or refund of an already signed document, built from exactly what was signed. */
    private function mirror(array $orig, string $invoiceType, string $txType): array|string
    {
        $body = json_decode((string)$orig['request_json'], true);
        if (!is_array($body)) {
            return 'The original request is not on file.';
        }
        $body['dateAndTimeOfIssue'] = date('c');
        $body['invoiceType'] = self::INVOICE_TYPES[$invoiceType];
        $body['transactionType'] = self::TRANSACTION_TYPES[$txType];
        $body['referentDocumentNumber'] = $orig['sdc_invoice_number'];
        $body['referentDocumentDT'] = $orig['sdc_time'];
        return $body;
    }

    /**
     * A cancellation (FRCS guideline 10.2): the signed document again as the opposite transaction, referring to it,
     * with the seller's own TIN as the buyer.
     */
    private function cancellation(array $orig, string $txType, string $invoiceType = 'normal'): array|string
    {
        $body = $this->mirror($orig, $invoiceType, $txType);
        if (!is_array($body)) {
            return $body;
        }
        $signed = (array)json_decode((string)($orig['response_json'] ?? ''), true);
        // FRCS returns the seller TIN with each receipt, and prints it first under the title.
        $tin = trim((string)($signed['tin'] ?? ''));
        if ($tin === '' && preg_match('/\A[^\n]*\n\s*(\d{5,20})\s*\n/', (string)($signed['journal'] ?? ''), $m)) {
            $tin = $m[1];
        }
        if ($tin === '') {
            return 'The seller TIN is not on the signed receipt, so the cancellation cannot be signed.';
        }
        $body['buyerId'] = $tin;
        unset($body['buyerCostCenterId']);
        return $body;
    }

    /* ---------------------------------------------------------------- tax labels */

    /** Ask FRCS for the rates in force and keep them. Returns why it failed, or null. */
    public function refreshTaxRates(int $tenantId): ?string
    {
        $client = (new VmsSettingsService($this->conn))->client($tenantId, self::$transport);
        if (is_string($client)) {
            return $client;
        }
        $res = $client->status();
        if (!$res['ok']) {
            $this->clearsByItself = !self::needsAction($res);
            return $res['message'];
        }
        $labels = self::labels($res['data']['currentTaxRates'] ?? []);
        if (!$labels) {
            return 'FRCS did not send any tax rates.';
        }
        $json = (string)json_encode($labels);
        $s = $this->conn->prepare('UPDATE vms_settings SET tax_rates_json = ?, tax_rates_at = NOW() WHERE tenant_id = ?');
        $s->bind_param('si', $json, $tenantId);
        $s->execute();
        return null;
    }

    /** label => rate and name, from the currentTaxRates group of a status answer. */
    public static function labels(array $group): array
    {
        $out = [];
        foreach ((array)($group['taxCategories'] ?? []) as $c) {
            foreach ((array)($c['taxRates'] ?? []) as $r) {
                if (isset($r['label'], $r['rate'])) {
                    $out[(string)$r['label']] = ['rate' => (float)$r['rate'], 'name' => (string)($c['name'] ?? ''), 'type' => (int)($c['categoryType'] ?? 0)];
                }
            }
        }
        return $out;
    }

    public function taxRates(int $tenantId): array
    {
        $s = (new VmsSettingsService($this->conn))->get($tenantId);
        return (array)json_decode((string)($s['tax_rates_json'] ?? ''), true);
    }

    /**
     * Why a sales line at this rate cannot be sold, or null. Only rates received from FRCS are accepted: if none have
     * ever been read they are read now. A rate already held is accepted without calling FRCS, so an outage does not
     * stop a sale; only a line about to be refused may refresh stale rates first.
     */
    public function lineRateProblem(int $tenantId, float $rate, string $chosen = ''): ?string
    {
        $known = $this->taxRates($tenantId);
        if ($known && $chosen === '' && array_filter($known, fn ($k) => abs($k['rate'] - $rate) < 0.005)
            && !$this->ambiguousRate($tenantId, $rate)) {
            return null;
        }
        $label = $this->labelForRate($tenantId, $rate, $chosen);
        return is_string($label) ? null : $label['error'];
    }

    /** Tax codes at this rate that do not agree on one FRCS label, so the line has to say which. */
    private function ambiguousRate(int $tenantId, float $rate): bool
    {
        $q = $this->conn->query('SELECT COUNT(DISTINCT fiscal_label) FROM tax_codes WHERE tenant_id = ' . $tenantId
            . " AND delete_flag = 0 AND applies_to <> 'purchase' AND ROUND(rate, 2) = " . round($rate, 2));
        return $q && (int)$q->fetch_row()[0] > 1;
    }

    /**
     * The FRCS label for a line's rate: the one set on the company's tax code, otherwise the only percentage label
     * FRCS has at that rate. Never guessed.
     *
     * @return string|array{error:string}
     */
    public function labelForRate(int $tenantId, float $rate, string $chosen = ''): string|array
    {
        $known = $this->taxRates($tenantId);
        $at = strtotime((string)((new VmsSettingsService($this->conn))->get($tenantId)['tax_rates_at'] ?? '')) ?: 0;
        if (!$this->ratesTried && (!$known || $at < time() - 6 * 3600)) {
            $this->ratesTried = true;
            // A failed refresh keeps the rates already held.
            $why = $this->refreshTaxRates($tenantId);
            if ($why !== null && !$known) {
                return ['error' => 'The FRCS tax labels could not be read: ' . $why];
            }
            $known = $this->taxRates($tenantId);
        }
        if (!$known) {
            return ['error' => 'The FRCS tax labels could not be read.'];
        }
        $pct = number_format($rate, 2);
        if ($chosen !== '') {
            return isset($known[$chosen]) && abs($known[$chosen]['rate'] - $rate) < 0.005
                ? $chosen : ['error' => "Tax label {$chosen} is not an FRCS label for {$pct}%."];
        }
        $set = [];
        $q = $this->conn->query('SELECT fiscal_label FROM tax_codes WHERE tenant_id = ' . $tenantId
            . " AND delete_flag = 0 AND applies_to <> 'purchase' AND ROUND(rate, 2) = " . round($rate, 2));
        $codes = $q ? $q->fetch_all(MYSQLI_ASSOC) : [];
        foreach ($codes as $r) {
            $set[] = (string)$r['fiscal_label'];
        }
        $labelled = array_values(array_unique(array_filter($set, fn ($l) => $l !== '')));
        if ($labelled) {
            // Every code at this rate must agree, or the line has to say which it is.
            if (count($labelled) > 1 || in_array('', $set, true)) {
                return ['error' => "There is more than one tax code at {$pct}%. Choose the FRCS label on the invoice line."];
            }
            if (!isset($known[$labelled[0]]) || abs($known[$labelled[0]]['rate'] - $rate) > 0.005) {
                return ['error' => "Tax label {$labelled[0]} is not an FRCS label for {$pct}%. Check the tax rates."];
            }
            return $labelled[0];
        }
        if (!$this->ratesTried && $at < time() - 60 && !array_filter($known, fn ($l) => abs($l['rate'] - $rate) < 0.005) && $this->refreshTaxRates($tenantId) === null) {
            $known = $this->taxRates($tenantId);   // a rate FRCS has introduced since the last read
        }
        $match = array_keys(array_filter($known, fn ($l) => $l['type'] === 0 && abs($l['rate'] - $rate) < 0.005));
        if (count($match) === 1) {
            return (string)$match[0];
        }
        return ['error' => "Set the FRCS label for the {$pct}% tax code (" . ($match ? 'choose from ' . implode(', ', $match) : 'FRCS has no label at this rate') . ').'];
    }
}
