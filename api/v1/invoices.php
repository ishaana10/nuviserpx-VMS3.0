<?php
/**
 * Invoices REST endpoint — Nuvis ERPX API v1
 *
 *   GET    /api/v1/invoices.php                 list (pagination: ?page, ?per_page; filters: ?status, ?party_id, ?invoice_no, ?from, ?to)
 *   GET    /api/v1/invoices.php?id=123          fetch one invoice with line items
 *   POST   /api/v1/invoices.php                 create invoice (fires invoice.created)
 *   PUT    /api/v1/invoices.php?id=123          update invoice (fires invoice.updated)
 *   PATCH  /api/v1/invoices.php?id=123          partial update (fires invoice.updated); {"status":"unpaid"} releases a draft
 *   POST body may carry external_ref (unique per tenant; a repeat returns the first invoice with duplicate:true) and status draft|unpaid
 *   A sale another system already signed with FRCS: send fiscal_invoice_number (and fiscal_time) on POST, or when a draft is
 *   released. Needs "Accept sales already signed by another system" in the FRCS VMS settings; the ERP then never signs it.
 *   POST   /api/v1/invoices.php?id=123&action=pay   record a payment against the invoice
 *   DELETE /api/v1/invoices.php?id=123          delete invoice (fires invoice.deleted)
 *
 * All operations are scoped to the API key's tenant. Responses are JSON.
 */

require_once(__DIR__ . '/auth.php');

use App\Support\IntegrationEvents;
use App\Services\ExternalInvoiceRef;

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$action = isset($_GET['action']) ? strtolower(trim($_GET['action'])) : '';

/* ----------------------------------------------------------------- helpers */

function inv_fetch($conn, int $tenant_id, int $id): ?array {
    $qry = $conn->query("SELECT i.*, p.name AS party_name, p.party_code, p.email AS party_email
        FROM `invoice_list` i INNER JOIN `party_list` p ON i.party_id = p.id
        WHERE i.id = '{$id}' AND i.tenant_id = '{$tenant_id}'");
    if (!$qry || $qry->num_rows === 0) return null;
    $row = $qry->fetch_assoc();
    $items = $conn->query("SELECT item_name, description, qty, unit_price, tax_rate, tax_amount, amount FROM `invoice_items` WHERE invoice_id = '{$id}'");
    $row['items'] = [];
    if ($items) { while ($it = $items->fetch_assoc()) { $row['items'][] = $it; } }
    return $row;
}

/* ----------------------------------------------------------------------- GET */

if ($method === 'GET') {
    check_permission('read_invoices');

    if ($id > 0) {
        $inv = inv_fetch($conn, $api_tenant_id, $id);
        if (!$inv) api_respond(404, ['status' => 'not_found', 'message' => 'Invoice not found.']);
        api_respond(200, ['status' => 'success', 'data' => $inv]);
    }

    // List with pagination + filters
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per_page = min(100, max(1, (int)($_GET['per_page'] ?? 25)));
    $offset = ($page - 1) * $per_page;

    $where = " WHERE i.tenant_id = '{$api_tenant_id}' ";
    if (!empty($_GET['invoice_no'])) {
        $where .= " AND i.invoice_no = '" . $conn->real_escape_string($_GET['invoice_no']) . "' ";
    }
    if (!empty($_GET['status'])) {
        $where .= " AND i.status = '" . $conn->real_escape_string($_GET['status']) . "' ";
    }
    if (!empty($_GET['party_id'])) {
        $where .= " AND i.party_id = '" . (int)$_GET['party_id'] . "' ";
    }
    if (!empty($_GET['from'])) {
        $where .= " AND i.invoice_date >= '" . $conn->real_escape_string($_GET['from']) . "' ";
    }
    if (!empty($_GET['to'])) {
        $where .= " AND i.invoice_date <= '" . $conn->real_escape_string($_GET['to']) . "' ";
    }

    $total_row = $conn->query("SELECT COUNT(*) AS c FROM `invoice_list` i {$where}")->fetch_assoc();
    $total = (int)($total_row['c'] ?? 0);

    $qry = $conn->query("SELECT i.*, p.name AS party_name, p.party_code
        FROM `invoice_list` i INNER JOIN `party_list` p ON i.party_id = p.id
        {$where} ORDER BY i.id DESC LIMIT {$per_page} OFFSET {$offset}");

    $data = [];
    if ($qry) {
        while ($row = $qry->fetch_assoc()) {
            $inv_id = (int)$row['id'];
            $items_qry = $conn->query("SELECT item_name, description, qty, unit_price, tax_rate, tax_amount, amount FROM `invoice_items` WHERE invoice_id = '{$inv_id}'");
            $row['items'] = [];
            if ($items_qry) { while ($it = $items_qry->fetch_assoc()) { $row['items'][] = $it; } }
            $data[] = $row;
        }
    }

    api_respond(200, [
        'status' => 'success',
        'pagination' => [
            'page' => $page,
            'per_page' => $per_page,
            'total' => $total,
            'total_pages' => (int)ceil($total / $per_page),
        ],
        'count' => count($data),
        'data' => $data,
    ]);
}

/* ---------------------------------------------------------------------- POST */

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

    // Payment action against an existing invoice
    if ($id > 0 && $action === 'pay') {
        check_permission('write_payments');
        $inv = inv_fetch($conn, $api_tenant_id, $id);
        if (!$inv) api_respond(404, ['status' => 'not_found', 'message' => 'Invoice not found.']);

        $fcRow = $conn->query("SELECT currency FROM `invoice_list` WHERE id = '{$id}' AND tenant_id = '{$api_tenant_id}'")->fetch_assoc();
        if (!empty($fcRow['currency'])) {
            api_respond(422, ['status' => 'failed', 'message' => 'This invoice is in ' . $fcRow['currency'] . '. Record the receipt in the application so the exchange difference is booked.']);
        }
        if (($inv['status'] ?? '') === 'draft' && (new \App\Services\FiscalisationService($conn))->enabled((int)$api_tenant_id)) {
            api_respond(409, ['status' => 'failed', 'message' => 'Issue the draft before recording a payment.']);
        }
        $amount = isset($input['amount']) ? (float)$input['amount'] : (float)$inv['balance'];
        if ($amount <= 0) api_respond(400, ['status' => 'failed', 'message' => 'Payment amount must be greater than zero.']);
        $amount = min($amount, (float)$inv['balance']);

        $pay_no = 'REC-' . date('Ym') . '-' . rand(1000, 9999);
        $pay_date = !empty($input['payment_date']) ? $conn->real_escape_string($input['payment_date']) : date('Y-m-d');
        $pmethod = !empty($input['method']) ? $conn->real_escape_string($input['method']) : 'cash';
        $pid = (int)$inv['party_id'];

        $conn->query("INSERT INTO `payment_list` SET
            `tenant_id` = '{$api_tenant_id}', `payment_no` = '{$pay_no}', `type` = 'receipt',
            `party_id` = '{$pid}', `payment_date` = '{$pay_date}', `amount` = '{$amount}',
            `method` = '{$pmethod}', `status` = 'posted'");
        $payment_id = (int)$conn->insert_id;

        $conn->query("INSERT INTO `payment_allocations` SET `payment_id` = '{$payment_id}', `invoice_id` = '{$id}', `amount` = '{$amount}'");

        // Recalculate invoice balance/status
        $sum = $conn->query("SELECT SUM(amount) AS paid FROM `payment_allocations` WHERE invoice_id = '{$id}'")->fetch_assoc();
        $tot_paid = (float)($sum['paid'] ?? 0);
        $inv_total = (float)$inv['total'];
        $inv_credit = (float)($conn->query("SELECT credited_amount FROM `invoice_list` WHERE id = '{$id}' AND tenant_id = '{$api_tenant_id}'")->fetch_assoc()['credited_amount'] ?? 0);
        $new_bal = \App\Services\CreditNoteService::outstanding($inv_total, $tot_paid, $inv_credit);
        $new_status = $tot_paid + $inv_credit >= $inv_total && $inv_total > 0 ? 'paid' : ($tot_paid + $inv_credit > 0 ? 'partially_paid' : 'unpaid');
        $conn->query("UPDATE `invoice_list` SET `paid_amount` = '{$tot_paid}', `balance` = '{$new_bal}', `status` = '{$new_status}' WHERE id = '{$id}' AND tenant_id = '{$api_tenant_id}'");

        \App\Services\NotificationService::safely($conn, fn ($n) => $n->paymentReceived((int)$api_tenant_id, $pid, $payment_id, (string)$pay_no, (float)$amount));
        api_emit(IntegrationEvents::PAYMENT_RECEIVED, [
            'payment_id' => $payment_id, 'payment_no' => $pay_no, 'party_id' => $pid,
            'party_name' => $inv['party_name'], 'party_email' => $inv['party_email'],
            'amount' => $amount, 'method' => $pmethod,
        ]);
        if ($new_status === 'paid' || $new_status === 'partially_paid') {
            api_emit($new_status === 'paid' ? IntegrationEvents::INVOICE_PAID : IntegrationEvents::INVOICE_PARTIALLY_PAID, [
                'invoice_id' => $id, 'invoice_no' => $inv['invoice_no'], 'party_id' => $pid,
                'party_name' => $inv['party_name'], 'party_email' => $inv['party_email'],
                'total' => $inv_total, 'paid_amount' => $tot_paid, 'balance' => $new_bal, 'status' => $new_status,
            ]);
        }

        api_respond(201, [
            'status' => 'success',
            'message' => 'Payment recorded.',
            'payment_id' => $payment_id,
            'invoice_status' => $new_status,
            'balance' => $new_bal,
        ]);
    }

    // Create invoice
    check_permission('write_invoices');

    $party_id = isset($input['party_id']) ? (int)$input['party_id'] : 0;
    $invoice_no = !empty($input['invoice_no']) ? $conn->real_escape_string($input['invoice_no']) : 'INV-' . date('Ym') . '-' . rand(1000, 9999);
    $invoice_date = !empty($input['invoice_date']) ? $conn->real_escape_string($input['invoice_date']) : date('Y-m-d');
    $due_date = !empty($input['due_date']) ? $conn->real_escape_string($input['due_date']) : date('Y-m-d', strtotime('+30 days'));
    $subtotal = isset($input['subtotal']) ? (float)$input['subtotal'] : 0;
    $tax_amount = isset($input['tax_amount']) ? (float)$input['tax_amount'] : 0;
    $discount = isset($input['discount']) ? (float)$input['discount'] : 0;
    $total = isset($input['total']) ? (float)$input['total'] : 0;
    $notes = isset($input['notes']) ? $conn->real_escape_string($input['notes']) : '';

    if ($party_id <= 0 || $total <= 0) {
        api_respond(400, ['status' => 'failed', 'message' => 'Valid party_id and total amount are required.']);
    }

    $new_status = isset($input['status']) ? (string)$input['status'] : null;
    if (!ExternalInvoiceRef::validStatus($new_status)) {
        api_respond(400, ['status' => 'failed', 'message' => "status must be 'draft' or 'unpaid'."]);
    }
    $new_status = $new_status ?? 'unpaid';
    $ext_ref = ExternalInvoiceRef::clean($input['external_ref'] ?? null);
    if ($ext_ref !== null) {
        $dup = ExternalInvoiceRef::find($conn, (int)$api_tenant_id, $ext_ref);
        if ($dup) {
            api_respond(200, ['status' => 'success', 'duplicate' => true, 'invoice_id' => (int)$dup['id'], 'invoice_no' => $dup['invoice_no']]);
        }
    }
    $ext_sql = $ext_ref !== null ? "'" . $conn->real_escape_string($ext_ref) . "'" : 'NULL';

    // Already signed by the system that made the sale?
    $fiscalSvc = new \App\Services\FiscalisationService($conn);
    $elsewhere = $fiscalSvc->externalInput((int)$api_tenant_id, $input['fiscal_invoice_number'] ?? null, $input['fiscal_time'] ?? null);
    if (isset($elsewhere['error'])) {
        api_respond(400, ['status' => 'failed', 'message' => $elsewhere['error']]);
    }
    if ($elsewhere && $new_status === 'draft') {
        api_respond(400, ['status' => 'failed', 'message' => 'A sale that is already signed cannot be a draft. Send it without a status, or send the number when the draft is released.']);
    }

    // A request that names no tax but has taxed lines would be signed as untaxed.
    if (!isset($input['tax_amount']) && (new \App\Services\FiscalisationService($conn))->enabled((int)$api_tenant_id)
        && array_filter((array)($input['items'] ?? []), fn ($it) => (float)($it['tax_rate'] ?? 0) > 0)) {
        api_respond(400, ['status' => 'failed', 'message' => 'tax_amount is required when lines carry tax and fiscal signing is on.']);
    }

    // Only tax rates received from FRCS may be sold (a sale signed elsewhere was checked by the system that signed it).
    if (!$elsewhere && $fiscalSvc->enabled((int)$api_tenant_id)) {
        foreach ((array)($input['items'] ?? []) as $it) {
            $rate = (float)($input['tax_amount'] ?? 0) == 0.0 ? 0.0 : (float)($it['tax_rate'] ?? 0);
            if ($why = $fiscalSvc->lineRateProblem((int)$api_tenant_id, $rate)) {
                api_respond(400, ['status' => 'failed', 'message' => $why]);
            }
        }
    }

    // Verify party belongs to this tenant
    $party_q = $conn->query("SELECT id, name, email FROM `party_list` WHERE id = '{$party_id}' AND tenant_id = '{$api_tenant_id}'");
    if (!$party_q || $party_q->num_rows === 0) {
        api_respond(422, ['status' => 'failed', 'message' => 'party_id does not belong to this tenant.']);
    }
    $party = $party_q->fetch_assoc();

    $errno = 0;
    $write = function () use ($conn, $input, $api_tenant_id, $invoice_no, $party_id, $invoice_date, $due_date, $subtotal, $tax_amount, $discount, $total, $new_status, $notes, $ext_sql, &$errno): int {
        $conn->query("INSERT INTO `invoice_list` SET
            `tenant_id` = '{$api_tenant_id}', `invoice_no` = '{$invoice_no}', `party_id` = '{$party_id}',
            `invoice_date` = '{$invoice_date}', `due_date` = '{$due_date}', `subtotal` = '{$subtotal}',
            `tax_amount` = '{$tax_amount}', `discount` = '{$discount}', `total` = '{$total}',
            `balance` = '{$total}', `status` = '{$new_status}', `notes` = '{$notes}', `external_ref` = {$ext_sql}");
        $errno = (int)$conn->errno;
        if ($conn->error) {
            \App\Support\Db::log($conn);
            return 0;
        }
        $inv_id = (int)$conn->insert_id;

        if (isset($input['items']) && is_array($input['items'])) {
            foreach ($input['items'] as $it) {
                $i_name = isset($it['item_name']) ? $conn->real_escape_string($it['item_name']) : 'API Item';
                $i_desc = isset($it['description']) ? $conn->real_escape_string($it['description']) : '';
                $i_qty = isset($it['qty']) ? (float)$it['qty'] : 1;
                $i_price = isset($it['unit_price']) ? (float)$it['unit_price'] : 0;
                $i_tax_rate = isset($it['tax_rate']) ? (float)$it['tax_rate'] : 0;
                $i_tax_amt = round(($i_qty * $i_price) * ($i_tax_rate / 100), 2);
                $i_amt = isset($it['amount']) ? (float)$it['amount'] : round(($i_qty * $i_price) + $i_tax_amt, 2);
                $conn->query("INSERT INTO `invoice_items` SET `invoice_id` = '{$inv_id}', `item_name` = '{$i_name}',
                    `description` = '{$i_desc}', `qty` = '{$i_qty}', `unit_price` = '{$i_price}',
                    `tax_rate` = '{$i_tax_rate}', `tax_amount` = '{$i_tax_amt}', `amount` = '{$i_amt}'");
            }
        }
        return $inv_id;
    };

    if ($elsewhere) {
        $saved = $fiscalSvc->recordExternal((int)$api_tenant_id, $elsewhere['number'], $elsewhere['time'], $write);
        $inv_id = (int)($saved['id'] ?? 0);
    } else {
        $saved = [];
        $inv_id = $write();
    }

    if ($inv_id <= 0 && $ext_ref !== null && ($errno === 1062 || isset($saved['used_by']))) {
        // A concurrent request with the same external_ref won the race: return its invoice.
        $dup = ExternalInvoiceRef::find($conn, (int)$api_tenant_id, $ext_ref);
        if ($dup) {
            api_respond(200, ['status' => 'success', 'duplicate' => true, 'invoice_id' => (int)$dup['id'], 'invoice_no' => $dup['invoice_no']]);
        }
    }
    if (isset($saved['used_by'])) {
        api_respond(409, ['status' => 'failed', 'message' => 'fiscal_invoice_number ' . $elsewhere['number'] . ' has already been used.']
            + ($saved['used_by'] > 0 ? ['invoice_id' => $saved['used_by']] : []));
    }
    if ($inv_id <= 0) {
        api_respond(500, ['status' => 'failed', 'message' => 'Failed to create invoice.']);
    }

    if (in_array($new_status, \App\Support\CustomerPortal::INVOICE_STATUSES, true)) {
        \App\Services\NotificationService::safely($conn, fn ($n) => $n->invoiceIssued((int)$api_tenant_id, (int)$party_id, $inv_id, (string)($conn->query('SELECT invoice_no FROM invoice_list WHERE id = ' . $inv_id . ' AND tenant_id = ' . (int)$api_tenant_id)->fetch_row()[0] ?? ''), (float)$total));
    }
    api_emit(IntegrationEvents::INVOICE_CREATED, [
        'invoice_id' => $inv_id, 'invoice_no' => $invoice_no, 'party_id' => $party_id,
        'party_name' => $party['name'], 'party_email' => $party['email'],
        'subtotal' => $subtotal, 'tax_amount' => $tax_amount, 'discount' => $discount,
        'total' => $total, 'balance' => $total, 'status' => $new_status,
        'invoice_date' => $invoice_date, 'due_date' => $due_date,
    ]);

    // A sale signed elsewhere is answered with its record; nothing is sent to FRCS for it.
    $fiscal = $elsewhere ? ['status' => 'external', 'sdc_invoice_number' => $elsewhere['number'], 'error_message' => null]
        : ($new_status === 'draft' ? null : $fiscalSvc->signInvoice((int)$api_tenant_id, $inv_id, true));

    api_respond(201, ($fiscal ? ['fiscal' => ['status' => $fiscal['status'], 'number' => $fiscal['sdc_invoice_number'], 'error' => $fiscal['error_message']]] : []) + [
        'status' => 'success',
        'message' => 'Invoice created successfully via API.',
        'invoice_id' => $inv_id,
        'invoice_no' => $invoice_no,
    ]);
}

/* -------------------------------------------------------------- PUT / PATCH */

if ($method === 'PUT' || $method === 'PATCH') {
    check_permission('write_invoices');
    if ($id <= 0) api_respond(400, ['status' => 'failed', 'message' => 'An invoice id is required for updates.']);

    $inv = inv_fetch($conn, $api_tenant_id, $id);
    if (!$inv) api_respond(404, ['status' => 'not_found', 'message' => 'Invoice not found.']);

    $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

    $fields = [];
    $allowed = ['invoice_no', 'invoice_date', 'due_date', 'subtotal', 'tax_amount', 'discount', 'total', 'notes', 'status'];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $input)) {
            if (in_array($f, ['subtotal', 'tax_amount', 'discount', 'total'], true)) {
                $fields[] = "`{$f}` = '" . (float)$input[$f] . "'";
            } else {
                $fields[] = "`{$f}` = '" . $conn->real_escape_string((string)$input[$f]) . "'";
            }
        }
    }
    $fiscalSvc = new \App\Services\FiscalisationService($conn);
    $elsewhere = $fiscalSvc->externalInput((int)$api_tenant_id, $input['fiscal_invoice_number'] ?? null, $input['fiscal_time'] ?? null);
    if (isset($elsewhere['error'])) {
        api_respond(400, ['status' => 'failed', 'message' => $elsewhere['error']]);
    }
    if (empty($fields)) api_respond(400, ['status' => 'failed', 'message' => 'No updatable fields supplied.']);
    if ($locked = (new \App\Services\FiscalisationService($conn))->lockProblem((int)$api_tenant_id, 'invoice', (int)$id)) {
        api_respond(409, ['status' => 'failed', 'message' => $locked]);
    }

    // Keep balance consistent if total changed
    if (array_key_exists('total', $input)) {
        $new_total = (float)$input['total'];
        $paid = (float)$inv['paid_amount'];
        $cr = (float)($conn->query("SELECT credited_amount FROM `invoice_list` WHERE id = '" . (int)$inv['id'] . "' AND tenant_id = '{$api_tenant_id}'")->fetch_assoc()['credited_amount'] ?? 0);
        $fields[] = "`balance` = '" . \App\Services\CreditNoteService::outstanding($new_total, $paid, $cr) . "'";
    }

    $update = "UPDATE `invoice_list` SET " . implode(', ', $fields) . " WHERE id = '{$id}' AND tenant_id = '{$api_tenant_id}'";
    if ($elsewhere) {
        // Only while the ERP has not issued it: after that it may already have been signed here.
        if (($inv['status'] ?? '') !== 'draft' || ($input['status'] ?? null) !== 'unpaid') {
            api_respond(409, ['status' => 'failed', 'message' => 'fiscal_invoice_number can only be added when a draft is released ({"status":"unpaid"}).']);
        }
        $saved = $fiscalSvc->recordExternal((int)$api_tenant_id, $elsewhere['number'], $elsewhere['time'], function () use ($conn, $update, $id): int {
            if (!$conn->query($update)) {
                \App\Support\Db::log($conn);
                return 0;
            }
            return $id;
        });
        if (isset($saved['used_by'])) {
            api_respond(409, ['status' => 'failed', 'message' => 'fiscal_invoice_number ' . $elsewhere['number'] . ' has already been used.']);
        }
        if (empty($saved['id'])) { api_respond(500, ['status' => 'failed', 'message' => 'Update failed.']); }
    } else {
        $conn->query($update);
        if ($conn->error) { \App\Support\Db::log($conn); api_respond(500, ['status' => 'failed', 'message' => 'Update failed.']); }
    }

    $updated = inv_fetch($conn, $api_tenant_id, $id);
    if (($updated['status'] ?? '') === 'cancelled') {
        (new \App\Services\FiscalisationService($conn))->voidUnsigned((int)$api_tenant_id, 'invoice', (int)$id);
    }
    if (($inv['status'] ?? '') === 'draft' && ($updated['status'] ?? '') !== 'draft') {
        (new \App\Services\FiscalisationService($conn))->signInvoice((int)$api_tenant_id, (int)$id, true);
    }

    // Releasing a draft makes it visible to the customer: tell them once.
    if (($inv['status'] ?? '') === 'draft' && in_array($updated['status'] ?? '', \App\Support\CustomerPortal::INVOICE_STATUSES, true)) {
        \App\Services\NotificationService::safely($conn, fn ($n) => $n->invoiceIssued((int)$api_tenant_id, (int)$updated['party_id'], (int)$id, (string)$updated['invoice_no'], (float)$updated['total']));
    }
    $event = (($input['status'] ?? '') === 'cancelled') ? IntegrationEvents::INVOICE_CANCELLED : IntegrationEvents::INVOICE_UPDATED;
    api_emit($event, [
        'invoice_id' => $id, 'invoice_no' => $updated['invoice_no'], 'party_id' => (int)$updated['party_id'],
        'party_name' => $updated['party_name'], 'party_email' => $updated['party_email'],
        'total' => (float)$updated['total'], 'balance' => (float)$updated['balance'], 'status' => $updated['status'],
    ]);

    api_respond(200, ['status' => 'success', 'message' => 'Invoice updated.', 'data' => $updated]);
}

/* -------------------------------------------------------------------- DELETE */

if ($method === 'DELETE') {
    check_permission('write_invoices');
    if ($id <= 0) api_respond(400, ['status' => 'failed', 'message' => 'An invoice id is required.']);

    $inv = inv_fetch($conn, $api_tenant_id, $id);
    if (!$inv) api_respond(404, ['status' => 'not_found', 'message' => 'Invoice not found.']);

    if ($locked = (new \App\Services\FiscalisationService($conn))->lockProblem((int)$api_tenant_id, 'invoice', (int)$id)) {
        api_respond(409, ['status' => 'failed', 'message' => $locked]);
    }
    if (!empty($inv['journal_id'])) {
        $conn->query("DELETE FROM `journal_entries` WHERE id = '" . (int)$inv['journal_id'] . "' AND tenant_id = '{$api_tenant_id}'");
    }
    (new \App\Services\FiscalisationService($conn))->voidUnsigned((int)$api_tenant_id, 'invoice', (int)$id);
    $conn->query("DELETE FROM `invoice_list` WHERE id = '{$id}' AND tenant_id = '{$api_tenant_id}'");

    api_emit(IntegrationEvents::INVOICE_DELETED, ['invoice_id' => $id, 'invoice_no' => $inv['invoice_no']]);
    api_respond(200, ['status' => 'success', 'message' => 'Invoice deleted.']);
}

api_respond(405, ['status' => 'method_not_allowed', 'message' => 'Supported methods: GET, POST, PUT, PATCH, DELETE']);
