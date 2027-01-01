<?php

declare(strict_types=1);

namespace App\Services;

/** FRCS VMS actions: connection settings, tax labels, retrying a signature and issuing a fiscal copy. */
class FiscalizationService
{
    private \mysqli $conn;
    private \SystemSettings $settings;

    public function __construct(\mysqli $conn, \SystemSettings $settings)
    {
        $this->conn = $conn;
        $this->settings = $settings;
    }

    private function tenantId(): int
    {
        return (int)$this->settings->active_tenant_id();
    }

    private function fiscal(): FiscalisationService
    {
        $name = trim((string)$this->settings->userdata('firstname') . ' ' . (string)$this->settings->userdata('lastname'));
        return new FiscalisationService($this->conn, (int)$this->settings->userdata('id'), $name);
    }

    private static function reply(bool $ok, string $msg): string
    {
        return (string)json_encode(['status' => $ok ? 'success' : 'failed', 'msg' => $msg], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** An uploaded certificate's bytes; null when none was chosen, false when the upload is not usable. */
    private static function upload(string $field): string|false|null
    {
        $f = $_FILES[$field] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        // Read straight from PHP's upload area: the certificate is only ever stored encrypted in the database.
        if ($f['error'] !== UPLOAD_ERR_OK || !is_string($f['tmp_name']) || !is_uploaded_file($f['tmp_name']) || filesize($f['tmp_name']) > 102400) {
            return false;
        }
        return (string)file_get_contents($f['tmp_name']);
    }

    public function save_tenant_vms_settings()
    {
        // The page says which company it was opened for: a stale tab must not save into the one switched to since.
        if ((int)($_POST['for_tenant'] ?? 0) !== $this->tenantId()) {
            return self::reply(false, 'You have switched to another company since this page was opened. Reload the page and try again.');
        }
        $pfx = self::upload('pfx');
        $ca = self::upload('ca_cer');
        if ($pfx === false || $ca === false) {
            return self::reply(false, 'The certificate file could not be uploaded. It must be under 100 KB.');
        }
        $in = [];
        foreach (['environment', 'vsdc_url', 'pfx_password', 'pac', 'enabled', 'pos_number', 'accept_external'] as $k) {
            $in[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        }
        $problem = (new VmsSettingsService($this->conn))->save($this->tenantId(), $in, $pfx, $ca);
        if ($problem !== null) {
            return self::reply(false, $problem);
        }
        $this->fiscal()->makeDue($this->tenantId());
        $this->settings->log_audit('Saved VMS settings', 'VMS Integration', 'Environment ' . ($in['environment'] === 'production' ? 'production' : 'sandbox') . ', signing ' . ($in['enabled'] || $in['environment'] === 'production' ? 'on' : 'off'));
        return self::reply(true, 'FRCS VMS settings saved.');
    }

    public function test_vms_connection()
    {
        $why = $this->fiscal()->refreshTaxRates($this->tenantId());
        return $why === null ? self::reply(true, 'Connected to FRCS. Tax labels updated.') : self::reply(false, $why);
    }

    /**
     * A few due documents of this company, started from the invoice list so the queue moves even where no cron job
     * has been set up. Nobody waits for it.
     */
    public function run_fiscal_queue()
    {
        $t = $this->tenantId();
        $fiscal = $this->fiscal();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // FRCS may be slow: do not hold up the user's other pages
        }
        $res = $fiscal->retryPending($t, 3, time() + 20);
        return (string)json_encode(['status' => 'success', 'signed' => $res['signed'], 'left' => $res['left']]);
    }

    public function retry_fiscal_document()
    {
        $t = $this->tenantId();
        $id = \App\Support\Input::int($_POST['id'] ?? 0);
        if (($_POST['source_type'] ?? '') === 'sign') {   // an issued invoice with no record yet: the id is the invoice's
            $d = $this->fiscal()->signInvoice($t, $id);
            return $d ? $this->outcome($d) : self::reply(false, 'There is nothing to sign for this invoice.');
        }
        $q = $this->conn->prepare('SELECT status FROM fiscal_documents WHERE id = ? AND tenant_id = ?');
        $q->bind_param('ii', $id, $t);
        $q->execute();
        $cur = $q->get_result()->fetch_assoc();
        if (!$cur) {
            return self::reply(false, 'That fiscal record was not found.');
        }
        // A 'pending' one can always be looked up: it blocks the invoice until FRCS has answered.
        if ($cur['status'] !== 'pending' && !$this->fiscal()->enabled($t)) {
            return self::reply(false, 'Fiscal signing is switched off for this company.');
        }
        return $this->outcome($this->fiscal()->retry($t, $id));
    }

    public function issue_fiscal_proforma()
    {
        $d = $this->fiscal()->signProforma($this->tenantId(), \App\Support\Input::int($_POST['id'] ?? 0));
        if ($d === null) {
            return self::reply(false, 'That quote was not found, or fiscal signing is off.');
        }
        return is_string($d) ? self::reply(false, $d) : $this->outcome($d);
    }

    public function refund_fiscal_proforma()
    {
        $d = $this->fiscal()->refundProforma($this->tenantId(), \App\Support\Input::int($_POST['id'] ?? 0));
        return $d === null ? self::reply(false, 'There is no signed pro forma to refund.') : $this->outcome($d);
    }

    public function training_sale()
    {
        $col = static fn (string $k, int $i): string => is_string($_POST[$k][$i] ?? null) ? $_POST[$k][$i] : '';
        $str = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        $lines = [];
        foreach (array_keys(is_array($_POST['name'] ?? null) ? $_POST['name'] : []) as $i) {
            if (trim($col('name', (int)$i)) !== '') {
                $lines[] = ['name' => $col('name', (int)$i), 'qty' => (float)$col('qty', (int)$i), 'price' => (float)$col('price', (int)$i),
                    'label' => $col('label', (int)$i), 'gtin' => $col('gtin', (int)$i)];
            }
        }
        $d = $this->fiscal()->signTraining($this->tenantId(), $str('token'), $lines, $str('buyer_tin'), $str('payment_type'));
        return is_string($d) ? self::reply(false, $d) : $this->outcome($d);
    }

    public function training_refund()
    {
        $d = $this->fiscal()->refundTraining($this->tenantId(), \App\Support\Input::int($_POST['id'] ?? 0));
        return $d === null ? self::reply(false, 'There is no signed training sale to refund.') : $this->outcome($d);
    }

    public function issue_fiscal_copy()
    {
        $type = ($_POST['source_type'] ?? '') === 'credit_note' ? 'credit_note' : 'invoice';
        $d = $this->fiscal()->copy($this->tenantId(), $type, \App\Support\Input::int($_POST['id'] ?? 0));
        if ($d === null) {
            return self::reply(false, 'A copy can only be made of a signed document while fiscal signing is on.');
        }
        return $this->outcome($d);
    }

    private function outcome(?array $d): string
    {
        if (($d['status'] ?? '') === 'signed') {
            $this->settings->log_audit('Signed with FRCS', 'VMS Integration', (string)$d['sdc_invoice_number']);
            return self::reply(true, 'Signed by FRCS: ' . $d['sdc_invoice_number']);
        }
        if (($d['status'] ?? '') === 'external') {
            return self::reply(false, 'This sale was signed by another system, so the ERP does not sign it.');
        }
        return self::reply(false, 'Not signed by FRCS: ' . (string)($d['error_message'] ?? 'try again shortly.'));
    }
}
