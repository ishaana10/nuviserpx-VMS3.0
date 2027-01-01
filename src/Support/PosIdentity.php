<?php

declare(strict_types=1);

namespace App\Support;

/** How this point of sale identifies itself: maker, software version and the company's serial number. */
final class PosIdentity
{
    public const MANUFACTURER = 'Nuvis Technologies';

    public static function serial(int $tenantId): string
    {
        return sprintf('NVX-%06d', $tenantId);
    }

    public static function line(int $tenantId): string
    {
        return 'Nuvis ERPX ' . AppVersion::get('version') . ' - ' . self::MANUFACTURER . ' - Serial ' . self::serial($tenantId);
    }
}
