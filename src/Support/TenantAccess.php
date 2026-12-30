<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A company that has been made inactive or deleted is closed: its staff, portal users and API keys are refused.
 * Plan status (trial, past due, ...) plays no part. Super administrators are never refused in the main app.
 */
final class TenantAccess
{
    public const STAFF_MESSAGE = "Your company's account is not active, so you cannot sign in. Please contact your service provider.";
    public const PORTAL_MESSAGE = 'This portal is not available because the company account is not active. Please contact the company.';
    public const API_MESSAGE = 'The company account for this API key is not active.';

    public static function closed(\mysqli $conn, int $tenantId): bool
    {
        $q = $conn->prepare('SELECT status, delete_flag FROM tenants WHERE id = ? LIMIT 1');
        if (!$q) {
            return false;
        }
        $q->bind_param('i', $tenantId);
        $q->execute();
        $r = $q->get_result()->fetch_assoc();
        return $r !== null && ((int)$r['status'] !== 1 || (int)$r['delete_flag'] !== 0);
    }

    /** Signs out whatever in this session belongs to a closed company. Returns the message to show, or null. */
    public static function endClosedSessions(\mysqli $conn): ?string
    {
        $message = null;
        $u = $_SESSION['userdata'] ?? null;
        if (is_array($u) && !empty($u['id']) && (int)($u['login_type'] ?? 0) === 1 && (int)($u['type'] ?? 0) !== 1
            && self::closed($conn, (int)($u['tenant_id'] ?? 0))) {
            unset($_SESSION['userdata']);
            $message = self::STAFF_MESSAGE;
        }
        foreach (['customer_portal', 'employee_portal'] as $key) {
            if (!empty($_SESSION[$key]['tenant_id']) && self::closed($conn, (int)$_SESSION[$key]['tenant_id'])) {
                if ($key === 'customer_portal') {
                    CustomerPortal::clearSession();
                } else {
                    unset($_SESSION[$key]);
                }
                $message = $message ?? self::PORTAL_MESSAGE;
            }
        }
        return $message;
    }
}
