<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Features that are built but not part of the current release. Switching one on here (and nowhere else) brings back its
 * menu entries, settings screens and actions.
 */
final class Features
{
    /** FRCS VMS integration: off unless the server's .env says VMS_ENABLED=1 (for testing before accreditation). */
    public static function vms(): bool
    {
        return (getenv('VMS_ENABLED') ?: '') === '1';
    }

    /** Pages that belong to a feature that is switched off. */
    private const PAGES = [
        'settings/vms_settings'    => 'vms',
        'reports/fiscal_daily'     => 'vms',
        'invoices/training'        => 'vms',
    ];

    public static function pageAvailable(string $page): bool
    {
        $page = trim($page, '/');
        return !isset(self::PAGES[$page]) || self::vms();
    }

    public const REFUSED = 'This feature is not part of this release.';
}
