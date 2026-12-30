<?php

declare(strict_types=1);

namespace App\Services;

/**
 * HTTPS client for the FRCS V-SDC (TaxCore protocol v3). Mutual TLS with the company's certificate plus the PAC
 * header. The certificate and key are handed to cURL from memory and are never written to disk. Server verification
 * is always on.
 */
final class VsdcClient
{
    /** @var callable(string,string,array<int,string>,?string):array{status:int,body:string,error:string,sent:bool} */
    private $transport;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $certPem,
        private readonly string $keyPem,
        private readonly string $pac,
        private readonly string $caPem = '',
        ?callable $transport = null
    ) {
        $this->transport = $transport ?? [$this, 'curl'];
    }

    /** Why this address may not be used, or null. Only FRCS hosts: the certificate and PAC go with every request. */
    public static function urlProblem(string $url): ?string
    {
        $p = parse_url($url);
        $host = strtolower((string)($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || !str_ends_with($host, '.frcs.org.fj') || isset($p['user']) || isset($p['query'])) {
            return 'The V-SDC address must be an https:// address on frcs.org.fj.';
        }
        return null;
    }

    public function createInvoice(array $body, string $requestId): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            return self::failure('The invoice contains text that cannot be sent.', false);
        }
        return $this->call('POST', '/api/v3/invoices', ['RequestId: ' . $requestId, 'Content-Type: application/json'], $json);
    }

    /** Tax rates in force, secure element id and server time. */
    public function status(): array
    {
        return $this->call('GET', '/api/v3/status', [], null, false);
    }

    /**
     * What FRCS signed for a RequestId: ok with data, ok with an empty array when it has nothing, or a failure.
     */
    public function lookup(string $requestId): array
    {
        return $this->call('GET', '/api/v3/invoices/' . rawurlencode($requestId), [], null, false);
    }

    /**
     * @return array{ok:bool,data:array,message:string,uncertain:bool,status:int}
     * "uncertain" means FRCS may have signed the document although no usable answer came back.
     */
    private function call(string $method, string $path, array $headers, ?string $body, bool $isInvoice = true): array
    {
        $headers = array_merge(['Accept: application/json', 'Accept-Language: en-US', 'PAC: ' . $this->pac], $headers);
        $res = ($this->transport)($method, rtrim($this->baseUrl, '/') . $path, $headers, $body);
        $status = (int)$res['status'];
        $data = json_decode((string)$res['body'], true);
        if ($status === 0) {
            return self::failure('FRCS could not be reached: ' . $res['error'], (bool)$res['sent']);
        }
        if ($status >= 200 && $status < 300) {
            if (!$isInvoice) {
                if (trim((string)$res['body']) === 'null') {
                    $data = [];
                }
                return is_array($data)
                    ? ['ok' => true, 'data' => $data, 'message' => '', 'uncertain' => false, 'status' => $status]
                    : self::failure('FRCS sent an answer that could not be read.', false, $status);
            }
            if (!is_array($data) || empty($data['invoiceNumber'])) {
                return self::failure('FRCS answered without a fiscal invoice number.', true, $status);
            }
            return ['ok' => true, 'data' => $data, 'message' => '', 'uncertain' => false, 'status' => $status];
        }
        return self::failure(self::errorText($status, is_array($data) ? $data : null), $status >= 500 || $status === 408, $status);
    }

    /** A readable message from an error answer (message plus modelState property/code pairs). */
    public static function errorText(int $status, ?array $data): string
    {
        $parts = [];
        if (!empty($data['message']) && is_string($data['message'])) {
            $parts[] = $data['message'];
        }
        foreach ((array)($data['modelState'] ?? []) as $m) {
            if (is_array($m)) {
                $codes = implode(', ', array_filter((array)($m['errors'] ?? []), 'is_scalar'));
                $parts[] = trim((string)($m['property'] ?? '') . ' ' . $codes);
            }
        }
        if (!$parts) {
            $parts[] = match ($status) {
                401, 403 => 'The certificate or PAC was not accepted.',
                default  => 'FRCS returned an error.',
            };
        }
        return mb_substr("{$status}: " . implode('; ', $parts), 0, 1000);
    }

    private static function failure(string $message, bool $uncertain, int $status = 0): array
    {
        return ['ok' => false, 'data' => [], 'message' => $message, 'uncertain' => $uncertain, 'status' => $status];
    }

    private function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSLCERT_BLOB   => $this->certPem,
            CURLOPT_SSLCERTTYPE    => 'PEM',
            CURLOPT_SSLKEY_BLOB    => $this->keyPem,
            CURLOPT_SSLKEYTYPE     => 'PEM',
        ];
        if ($this->caPem !== '' && defined('CURLOPT_CAINFO_BLOB')) {
            $opts[CURLOPT_CAINFO_BLOB] = $this->systemCa() . "\n" . $this->caPem;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $result = [
            'status' => $out === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body'   => $out === false ? '' : (string)$out,
            'error'  => curl_error($ch),
            // Bytes left this server, so the request may have reached FRCS.
            'sent'   => (int)curl_getinfo($ch, CURLINFO_REQUEST_SIZE) > 0,
        ];
        curl_close($ch);
        return $result;
    }

    private function systemCa(): string
    {
        $loc = openssl_get_cert_locations();
        foreach ([ini_get('curl.cainfo'), getenv('SSL_CERT_FILE'), $loc['default_cert_file'] ?? '', '/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'] as $f) {
            if ($f && is_readable((string)$f)) {
                return (string)file_get_contents((string)$f);
            }
        }
        return '';
    }
}
