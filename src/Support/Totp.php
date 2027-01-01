<?php

declare(strict_types=1);

namespace App\Support;

/** Time-based one-time passwords (RFC 6238: SHA1, 6 digits, 30 seconds), as authenticator apps make them. */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new 160-bit secret, written in base32. */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $raw): string
    {
        $bits = '';
        foreach ($raw === '' ? [] : str_split($raw) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach ($bits === '' ? [] : str_split($bits, 5) as $five) {
            $out .= self::ALPHABET[bindec(str_pad($five, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = (string)preg_replace('/[^A-Z2-7]/', '', strtoupper($text));
        $bits = '';
        foreach ($text === '' ? [] : str_split($text) as $c) {
            $bits .= str_pad(decbin((int)strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int)bindec($byte));
            }
        }
        return $out;
    }

    /** The code for one 30-second step, from the raw (not base32) secret. */
    public static function code(string $key, int $step, int $digits = self::DIGITS): string
    {
        $h = hash_hmac('sha1', pack('J', $step), $key, true);
        $o = ord($h[19]) & 0x0f;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;
        return str_pad((string)($n % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** The time step a typed code belongs to, one step either side of now, or null when it belongs to none. */
    public static function matchStep(string $secret, string $code, int $now): ?int
    {
        $key = self::base32Decode($secret);
        $code = str_replace(' ', '', $code);
        if ($key === '' || !preg_match('/^\d{' . self::DIGITS . '}$/D', $code)) {
            return null;
        }
        $current = intdiv($now, self::PERIOD);
        foreach ([0, -1, 1] as $d) {
            if (hash_equals(self::code($key, $current + $d), $code)) {
                return $current + $d;
            }
        }
        return null;
    }

    /** The address an authenticator app reads from the QR code. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $issuer = rawurlencode(str_replace(':', ' ', $issuer));
        return 'otpauth://totp/' . $issuer . ':' . rawurlencode($account) . '?secret=' . $secret
            . '&issuer=' . $issuer . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /** A QR code drawn on this server (nothing is sent anywhere), as an image address for an <img> tag. */
    public static function qrDataUri(string $text): string
    {
        require_once dirname(__DIR__, 2) . '/libs/phpqrcode/phpqrcode.php';
        $rows = \QRcode::text($text, false, QR_ECLEVEL_M);
        $quiet = 4;
        $size = count($rows) + 2 * $quiet;
        $path = '';
        foreach ($rows as $y => $row) {
            foreach (str_split($row) as $x => $dot) {
                if ($dot === '1') {
                    $path .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h1v1h-1z';
                }
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . ($size * 4) . '" height="' . ($size * 4) . '" viewBox="0 0 ' . $size . ' ' . $size
            . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
