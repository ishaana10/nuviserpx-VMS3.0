<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Crypto;
use mysqli;

/** A company's VMS connection: certificate, password, PAC and address. Secrets are encrypted in the database. */
final class VmsSettingsService
{
    public const SANDBOX_URL = 'https://vsdc.sandbox.vms.frcs.org.fj';

    public function __construct(private readonly mysqli $conn) {}

    public function get(int $tenantId): ?array
    {
        $s = $this->conn->prepare('SELECT * FROM vms_settings WHERE tenant_id = ?');
        $s->bind_param('i', $tenantId);
        $s->execute();
        return $s->get_result()->fetch_assoc() ?: null;
    }

    /**
     * Open a PKCS#12 file. Returns ['cert','key','subject','expires_at'] or ['error'].
     */
    public static function openPfx(string $pfx, string $password): array
    {
        while (openssl_error_string() !== false) {
        }
        $out = [];
        if (!openssl_pkcs12_read($pfx, $out, $password)) {
            $why = (string)openssl_error_string();
            if (stripos($why, 'unsupported') !== false) {
                return ['error' => 'This server cannot open the certificate\'s old encryption format. Re-export the .pfx with AES-256 encryption and upload it again.'];
            }
            return ['error' => 'The certificate could not be opened. Check the file and its password.'];
        }
        $x = openssl_x509_parse($out['cert']) ?: [];
        $cn = $x['subject']['CN'] ?? 'Certificate';
        $chain = $out['cert'] . implode('', $out['extracerts'] ?? []);
        return [
            'cert'       => $chain,
            'fingerprint' => (string)openssl_x509_fingerprint($out['cert'], 'sha256'),
            'key'        => $out['pkey'],
            'subject'    => is_array($cn) ? (string)end($cn) : (string)$cn,
            'expires_at' => date('Y-m-d H:i:s', (int)($x['validTo_time_t'] ?? 0)),
        ];
    }

    /**
     * Save the settings. Blank password, PAC and certificate keep what is stored.
     * @return ?string why nothing was saved, or null
     */
    public function save(int $tenantId, array $in, ?string $pfx = null, ?string $caPem = null): ?string
    {
        $cur = $this->get($tenantId) ?? [];
        $env = ($in['environment'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox';
        $url = trim((string)($in['vsdc_url'] ?? ''));
        if ($url === '') {
            $url = $env === 'sandbox' ? self::SANDBOX_URL : '';
        }
        if ($url === '') {
            return 'Enter the V-SDC address FRCS gave you for production.';
        }
        if ($problem = VsdcClient::urlProblem($url)) {
            return $problem;
        }
        if (str_contains((string)parse_url($url, PHP_URL_HOST), 'sandbox') !== ($env === 'sandbox')) {
            return 'The V-SDC address does not match the environment chosen.';
        }
        $password = (string)($in['pfx_password'] ?? '');
        $pac = trim((string)($in['pac'] ?? ''));
        if ($pac !== '' && !preg_match('/^[A-Za-z0-9]{1,32}$/', $pac)) {
            return 'The PAC is letters and numbers only.';
        }
        $pfxEnc = (string)($cur['pfx_enc'] ?? '');
        $passEnc = (string)($cur['pfx_password_enc'] ?? '');
        $subject = $cur['cert_subject'] ?? null;
        $expires = $cur['cert_expires_at'] ?? null;
        $print = (string)($cur['cert_fingerprint'] ?? '');
        if ($pfx !== null || $password !== '') {
            $raw = $pfx ?? (string)base64_decode(Crypto::decrypt($pfxEnc), true);
            $pass = $password !== '' ? $password : Crypto::decrypt($passEnc);
            $open = self::openPfx($raw, $pass);
            if (isset($open['error'])) {
                return $open['error'];
            }
            $pfxEnc = Crypto::encrypt(base64_encode($raw));
            $passEnc = Crypto::encrypt($pass);
            $subject = mb_substr($open['subject'], 0, 190);
            $expires = $open['expires_at'];
            $print = $open['fingerprint'];
            if (strtotime($expires) <= time()) {
                return 'This certificate has expired.';
            }
        }
        $pacEnc = $pac !== '' ? Crypto::encrypt($pac) : (string)($cur['pac_enc'] ?? '');
        $ca = (string)($cur['ca_pem'] ?? '');
        if ($caPem !== null) {
            // Accept PEM or DER (.cer) and keep PEM.
            if (!str_contains($caPem, '-----BEGIN CERTIFICATE-----')) {
                $caPem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($caPem), 64, "\n") . "-----END CERTIFICATE-----\n";
            }
            if (openssl_x509_read($caPem) === false) {
                return 'The FRCS authority certificate could not be read.';
            }
            $ca = $caPem;
        }
        // In production every company signs as its own taxpayer. (The sandbox lets one test certificate be shared.)
        if ($env === 'production') {
            $old = $this->conn->query("SELECT tenant_id, pfx_enc, pfx_password_enc FROM vms_settings WHERE cert_fingerprint = '' AND pfx_enc <> ''");
            foreach ($old ? $old->fetch_all(MYSQLI_ASSOC) : [] as $row) {
                $open = self::openPfx((string)base64_decode(Crypto::decrypt((string)$row['pfx_enc']), true), Crypto::decrypt((string)$row['pfx_password_enc']));
                if (isset($open['fingerprint'])) {
                    $u = $this->conn->prepare('UPDATE vms_settings SET cert_fingerprint = ?, updated_at = updated_at WHERE tenant_id = ?');
                    $u->bind_param('si', $open['fingerprint'], $row['tenant_id']);
                    $u->execute();
                    if ((int)$row['tenant_id'] === $tenantId && $print === '') {
                        $print = $open['fingerprint'];
                    }
                }
            }
        }
        if ($env === 'production' && $print !== '') {
            $q = $this->conn->prepare("SELECT 1 FROM vms_settings WHERE cert_fingerprint = ? AND environment = 'production' AND tenant_id <> ?");
            $q->bind_param('si', $print, $tenantId);
            $q->execute();
            if ($q->get_result()->fetch_row()) {
                return 'This certificate is already used by another company on this server. Each company needs its own from FRCS.';
            }
        }
        // Production sales are always signed, and a company that has made one stays in production.
        if ($env !== 'production' && ($cur['environment'] ?? '') === 'production' && $this->hasProductionSales($tenantId)) {
            return 'This company has signed sales with FRCS in production, so it cannot go back to the sandbox.';
        }
        $enabled = $env === 'production' || !empty($in['enabled']) ? 1 : 0;
        $pos = array_key_exists('pos_number', $in) ? trim((string)$in['pos_number']) : (string)($cur['pos_number'] ?? '');
        if (mb_strlen($pos) > 60) {
            return 'The POS number is at most 60 characters.';
        }
        if ($enabled && ($pfxEnc === '' || $pacEnc === '')) {
            return 'Upload the certificate and enter the PAC before switching fiscal signing on.';
        }
        $external = array_key_exists('accept_external', $in) ? (int)!empty($in['accept_external']) : (int)($cur['accept_external'] ?? 0);
        // Updated in place so the tax labels already read are kept. enabled_at is when signing was (last) switched on.
        $newEnv = ($cur['environment'] ?? $env) !== $env ? 1 : 0;
        $startsNow = $enabled && empty($cur['enabled']) ? 1 : 0;
        $s = $this->conn->prepare('INSERT INTO vms_settings (tenant_id, enabled, environment, vsdc_url, pfx_enc, pfx_password_enc, pac_enc, cert_subject, cert_expires_at, ca_pem, pos_number)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), environment = VALUES(environment), vsdc_url = VALUES(vsdc_url), pfx_enc = VALUES(pfx_enc),
                pfx_password_enc = VALUES(pfx_password_enc), pac_enc = VALUES(pac_enc), cert_subject = VALUES(cert_subject),
                cert_expires_at = VALUES(cert_expires_at), ca_pem = VALUES(ca_pem), pos_number = VALUES(pos_number)');
        $s->bind_param('iisssssssss', $tenantId, $enabled, $env, $url, $pfxEnc, $passEnc, $pacEnc, $subject, $expires, $ca, $pos);
        if (!$s->execute()) {
            return 'The settings could not be saved.';
        }
        if ($startsNow) {
            $this->conn->query('UPDATE vms_settings SET enabled_at = NOW() WHERE tenant_id = ' . $tenantId);
        }
        $f = $this->conn->prepare('UPDATE vms_settings SET cert_fingerprint = ?, accept_external = ? WHERE tenant_id = ?');
        $f->bind_param('sii', $print, $external, $tenantId);
        $f->execute();
        if ($newEnv) {
            $this->conn->query('UPDATE vms_settings SET tax_rates_json = NULL, tax_rates_at = NULL WHERE tenant_id = ' . $tenantId);
        }
        return null;
    }

    public function hasProductionSales(int $tenantId): bool
    {
        $q = $this->conn->query("SELECT 1 FROM fiscal_documents WHERE tenant_id = {$tenantId} AND environment = 'production' AND status = 'signed' LIMIT 1");
        return (bool)($q && $q->num_rows);
    }

    /**
     * The POS number FRCS asks for on every fiscal document: accreditation number / software version.
     * VMS_ACCREDITATION_NO in .env is the number FRCS gave NuvisERPX, the same for every company. Give it with a
     * version ("80/3.0.0") only if FRCS confirms later updates are covered by it. Until then: what the company typed.
     */
    public static function posNumber(string $typed, string $invoiceNo): string
    {
        $no = trim((string)getenv('VMS_ACCREDITATION_NO'));
        if ($no !== '') {
            return str_contains($no, '/') ? $no : $no . '/' . \App\Support\AppVersion::get('version');
        }
        return trim($typed) !== '' ? trim($typed) : $invoiceNo;
    }

    /** A client for this company, or an explanation of what is missing. */
    public function client(int $tenantId, ?callable $transport = null): VsdcClient|string
    {
        $c = $this->get($tenantId);
        if (!$c || $c['pfx_enc'] === '' || $c['pac_enc'] === '') {
            return 'The VMS certificate and PAC are not set up for this company.';
        }
        if ($problem = VsdcClient::urlProblem((string)$c['vsdc_url'])) {
            return $problem;
        }
        $open = self::openPfx((string)base64_decode(Crypto::decrypt((string)$c['pfx_enc']), true), Crypto::decrypt((string)$c['pfx_password_enc']));
        if (isset($open['error'])) {
            return $open['error'];
        }
        return new VsdcClient((string)$c['vsdc_url'], $open['cert'], $open['key'], Crypto::decrypt((string)$c['pac_enc']), (string)$c['ca_pem'], $transport);
    }
}
