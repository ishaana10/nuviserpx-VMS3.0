<?php

declare(strict_types=1);

namespace App\Support;

/** How this point of sale identifies itself: maker, software version and the company's serial number. */
final class PosIdentity
{
    public const MANUFACTURER = 'Nuvis Technologies';

    /** NVX-MMYYYY-NNN: the month and year the company joined, then its company number. It never changes. */
    public static function serial(int $tenantId): string
    {
        static $joined = [];
        $db = $GLOBALS['conn'] ?? null;   // set by config.php; the receipt renderers are given no connection
        if (!isset($joined[$tenantId]) && $db instanceof \mysqli) {
            $q = $db->query("SELECT DATE_FORMAT(date_created, '%m%Y') FROM tenants WHERE id = " . $tenantId);
            if ($month = $q ? ($q->fetch_row()[0] ?? null) : null) {
                $joined[$tenantId] = $month;
            }
        }
        return sprintf('NVX-%s-%03d', $joined[$tenantId] ?? '000000', $tenantId);
    }

    public static function line(int $tenantId): string
    {
        return 'Nuvis ERPX ' . AppVersion::get('version') . ' - ' . self::MANUFACTURER . ' - Serial ' . self::serial($tenantId);
    }
}
