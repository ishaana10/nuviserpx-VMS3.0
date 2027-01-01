<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Crypto;
use App\Support\Permissions;
use App\Support\Totp;
use mysqli;

/**
 * Two-factor sign-in for staff logins (the `users` table).
 *
 * Policy (system setting sec_2fa_enforcement): disabled (default) prompts nobody; optional prompts those who have set it
 * up; admins also makes super administrators and company administrators set it up; all makes every staff user set it up.
 * A company administrator is a login whose own active role grants users_manage.
 *
 * Without APP_KEY nobody new is enrolled or made to enrol: the secret would be tied to the database password.
 * Anything the database cannot answer while a policy is on raises an error: nobody gets in on a failed query.
 */
final class TwoFactorService
{
    public const SETTING = 'sec_2fa_enforcement';
    public const POLICIES = ['disabled', 'optional', 'admins', 'all'];
    public const BACKUP_CODES = 10;
    /** Seconds the second step of a sign-in stays open. */
    public const PENDING_SECONDS = 300;
    /** Seconds to scan the code and set it up, and to save the backup codes. */
    public const ENROL_SECONDS = 900;
    /** Wrong codes one account may enter in a calendar day. */
    public const DAILY_WRONG_LIMIT = 30;
    /** How long a browser session shows the same set-up key to the same user. */
    private const SETUP_SECONDS = 3600;
    private const BACKUP_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(private readonly mysqli $conn)
    {
    }

    /** Why a settings form cannot be saved: the policy takes only its listed values, under its exact name (the database ignores case). */
    public static function settingProblem(array $post): ?string
    {
        foreach ($post as $key => $value) {
            if (strcasecmp(trim((string)$key), self::SETTING) === 0 && ($key !== self::SETTING || !in_array($value, self::POLICIES, true))) {
                return 'Choose a two-factor requirement from the list. Nothing was saved.';
            }
            if ($key === self::SETTING && in_array($value, ['admins', 'all'], true) && !Crypto::hasAppKey()) {
                return 'Two-factor sign-in cannot be made mandatory until APP_KEY is set in the server\'s .env file. Set it, or choose Disabled or Optional. Nothing was saved.';
            }
        }
        return null;
    }

    public function policy(): string
    {
        // Nothing is enforced until the upgrade has run (see migration 073): an older saved choice did nothing.
        $r = $this->run("SELECT meta_value FROM system_info WHERE meta_field = ? AND EXISTS (SELECT 1 FROM system_info WHERE meta_field = 'sec_2fa_baseline') ORDER BY id DESC LIMIT 1", 's', self::SETTING)->get_result()->fetch_assoc();
        $v = (string)($r['meta_value'] ?? '');
        if ($v === '') {
            return 'disabled';
        }
        // A value nobody can choose on the settings page forces nobody, but keeps protecting those who have set it up.
        return in_array($v, self::POLICIES, true) ? $v : 'optional';
    }

    /** What stands between a right password and a session: 'none', 'verify' (enter a code) or 'enrol' (set it up now). */
    public function requirement(int $userId): string
    {
        $policy = $this->policy();
        if ($policy === 'disabled') {
            return 'none';
        }
        $u = $this->user($userId);
        if (!$u || $this->isExempt($userId)) {
            return 'none';
        }
        if ($this->isEnrolled($userId)) {
            return 'verify';
        }
        return $this->mandatory($u, $policy) && Crypto::hasAppKey() ? 'enrol' : 'none';
    }

    /** Would this account have to set two-factor up now, were APP_KEY set? */
    public function enforcementSkipped(int $userId): bool
    {
        // APP_KEY first: with it set (the normal case) nothing is read.
        return !Crypto::hasAppKey() && in_array($this->policy(), ['admins', 'all'], true) && $this->isMandatory($userId) && !$this->isEnrolled($userId);
    }

    /** Records a sign-in that was let through on the password alone because APP_KEY is missing. */
    public function noteSkipped(int $userId): void
    {
        if (!$this->enforcementSkipped($userId)) {
            return;
        }
        $u = $this->user($userId);
        $msg = "Two-factor sign-in is required for '{$u['username']}' (#{$userId}) but was not asked for: APP_KEY is not set on the server.";
        error_log('[two-factor] ' . $msg);
        $this->audit((int)$u['tenant_id'], $userId, 'Two-Factor Not Enforced', $msg);
    }

    /** Does this account hold anything beyond what the acting user holds? @param string[] $actorPermissions */
    public function outranks(int $targetId, array $actorPermissions): bool
    {
        $u = $this->user($targetId);
        return $u !== null && ((int)$u['type'] === 1 || array_diff($this->rolePermissions($u) ?? Permissions::DEFAULT_STAFF, $actorPermissions) !== []);
    }

    /** Must this account have two-factor sign-in? */
    public function isMandatory(int $userId): bool
    {
        $u = $this->user($userId);
        return $u !== null && !$this->isExempt($userId) && $this->mandatory($u, $this->policy());
    }

    private function mandatory(array $u, string $policy): bool
    {
        return $policy === 'all' || ($policy === 'admins' && ((int)$u['type'] === 1 || $this->isCompanyAdmin($u)));
    }

    private function isCompanyAdmin(array $u): bool
    {
        return in_array('users_manage', $this->rolePermissions($u) ?? [], true);
    }

    /** @return string[]|null the permissions of the account's own active role, or null when it has none */
    private function rolePermissions(array $u): ?array
    {
        $role = (int)$u['role_id'];
        $tenant = (int)$u['tenant_id'];
        $r = $this->run("SELECT permissions FROM roles WHERE id = ? AND tenant_id = ? AND status = 1 AND delete_flag = 0", 'ii', $role, $tenant)->get_result()->fetch_assoc();
        return $r ? Permissions::parse((string)$r['permissions']) : null;
    }

    private function user(int $id): ?array
    {
        return $this->run("SELECT id, tenant_id, type, role_id, username, password FROM users WHERE id = ?", 'i', $id)->get_result()->fetch_assoc() ?: null;
    }

    private function row(int $userId): ?array
    {
        return $this->run("SELECT secret, last_step, exempt FROM user_two_factor WHERE user_id = ?", 'i', $userId)->get_result()->fetch_assoc() ?: null;
    }

    public function isEnrolled(int $userId): bool
    {
        return (string)($this->row($userId)['secret'] ?? '') !== '';
    }

    /** An exemption never applies to a super administrator, even one promoted after it was given. */
    public function isExempt(int $userId): bool
    {
        return (int)($this->row($userId)['exempt'] ?? 0) === 1 && (int)($this->user($userId)['type'] ?? 0) !== 1;
    }

    /* ---------------------------------------------------------------- codes */

    /**
     * Switch two-factor on, proving the authenticator app holds $secret.
     *
     * @return string[]|null the backup codes (shown once), or null when the code is wrong or it is already on
     */
    public function enrol(int $userId, string $secret, string $code): ?array
    {
        $step = Crypto::hasAppKey() ? Totp::matchStep($secret, $code, time()) : null;
        if ($step === null) {
            return null;
        }
        $stored = Crypto::encrypt($secret);
        $this->run("INSERT IGNORE INTO user_two_factor (user_id) VALUES (?)", 'i', $userId);
        $won = $this->run("UPDATE user_two_factor SET secret = ?, enabled_at = NOW(), last_step = ? WHERE user_id = ? AND secret IS NULL", 'sii', $stored, $step, $userId)->affected_rows;
        return $won === 1 ? $this->regenerateBackupCodes($userId) : null;
    }

    /** Accepts an authenticator code or a backup code, each only once. @return 'totp'|'backup'|null */
    public function verifyCode(int $userId, string $code): ?string
    {
        $row = $this->row($userId);
        $secret = (string)($row['secret'] ?? '');
        if ($secret === '') {
            return null;
        }
        $digits = str_replace(' ', '', trim($code));
        if (preg_match('/^\d{6}$/D', $digits)) {
            $plain = Crypto::isEncrypted($secret) ? Crypto::decrypt($secret) : '';
            if ($plain === '') {
                error_log("[two-factor] could not decrypt the stored secret of user #{$userId}: check that APP_KEY is unchanged. Backup codes still work; bin/reset-2fa.php resets the account.");
            }
            $step = Totp::matchStep($plain, $digits, time());
            if ($step === null) {
                return null;
            }
            // One statement: two requests with the same code cannot both move the step forward.
            $n = $this->run("UPDATE user_two_factor SET last_step = ? WHERE user_id = ? AND last_step < ?", 'iii', $step, $userId, $step)->affected_rows;
            return $n === 1 ? 'totp' : null;
        }
        $hash = $this->backupHash($userId, $code);
        $n = $this->run("UPDATE user_two_factor_codes SET used_at = NOW() WHERE user_id = ? AND code_hash = ? AND used_at IS NULL", 'is', $userId, $hash)->affected_rows;
        return $n >= 1 ? 'backup' : null;
    }

    private function backupHash(int $userId, string $code): string
    {
        return hash('sha256', $userId . '|' . preg_replace('/[^a-z0-9]/', '', strtolower($code)));
    }

    /** @return string[] a fresh set; every earlier code stops working */
    public function regenerateBackupCodes(int $userId): array
    {
        $this->run("DELETE FROM user_two_factor_codes WHERE user_id = ?", 'i', $userId);
        $codes = [];
        while (count($codes) < self::BACKUP_CODES) {
            $raw = '';
            for ($i = 0; $i < 12; $i++) {
                $raw .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
            }
            $code = implode('-', str_split($raw, 4));
            $codes[$code] = $code;
            $this->run("INSERT INTO user_two_factor_codes (user_id, code_hash) VALUES (?, ?)", 'is', $userId, $this->backupHash($userId, $code));
        }
        return array_values($codes);
    }

    public function backupCodesLeft(int $userId): int
    {
        return (int)$this->run("SELECT COUNT(*) n FROM user_two_factor_codes WHERE user_id = ? AND used_at IS NULL", 'i', $userId)->get_result()->fetch_assoc()['n'];
    }

    /**
     * Run one guess at a code (or password and code) under the per-account limit. The account is locked for the length
     * of the check, so guesses sent at the same moment are counted one by one.
     *
     * @param callable():bool $check
     * @param bool $countsDaily false when no code is being guessed (a password-only check)
     * @return array{status:'ok'|'wrong'|'locked',wait:int,daily?:bool}
     */
    public function attempt(int $userId, string $ip, callable $check, bool $countsDaily = true): array
    {
        $who = 'uid:' . $userId;
        $lock = 'nv2fa:' . substr(hash('sha256', (string)$this->conn->query('SELECT DATABASE()')->fetch_row()[0] . $who), 0, 40);
        if ((int)($this->run("SELECT GET_LOCK(?, 10) l", 's', $lock)->get_result()->fetch_assoc()['l'] ?? 0) !== 1) {
            return ['status' => 'locked', 'wait' => 10];
        }
        try {
            if ($countsDaily && $this->wrongToday($userId) >= self::DAILY_WRONG_LIMIT) {
                $left = (int)$this->conn->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), CURDATE() + INTERVAL 1 DAY)')->fetch_row()[0];
                return ['status' => 'locked', 'wait' => max(1, $left), 'daily' => true];
            }
            $throttle = new AuthThrottleService($this->conn);
            $wait = $throttle->check('two_factor', $who, $ip);
            if ($wait > 0) {
                return ['status' => 'locked', 'wait' => $wait];
            }
            if ($check()) {
                $throttle->clear('two_factor', $who, $ip);
                return ['status' => 'ok', 'wait' => 0];
            }
            $throttle->record('two_factor', $who, $ip);
            if ($countsDaily) {
                $this->countWrong($userId);
            }
            return ['status' => 'wrong', 'wait' => 0];
        } finally {
            $this->run("SELECT RELEASE_LOCK(?)", 's', $lock)->get_result();
        }
    }

    private function wrongToday(int $userId): int
    {
        return (int)($this->run("SELECT fail_count FROM user_two_factor WHERE user_id = ? AND fail_day = CURDATE()", 'i', $userId)->get_result()->fetch_assoc()['fail_count'] ?? 0);
    }

    /** Called under the account lock, so the limit is reached (and reported) exactly once a day. */
    private function countWrong(int $userId): void
    {
        $this->run("INSERT INTO user_two_factor (user_id, fail_day, fail_count) VALUES (?, CURDATE(), 1)
            ON DUPLICATE KEY UPDATE fail_count = IF(fail_day = CURDATE(), fail_count + 1, 1), fail_day = CURDATE()", 'i', $userId);
        if ($this->wrongToday($userId) !== self::DAILY_WRONG_LIMIT || !($u = $this->user($userId))) {
            return;
        }
        $limit = self::DAILY_WRONG_LIMIT;
        $this->audit((int)$u['tenant_id'], $userId, 'Two-Factor Daily Limit', "{$limit} wrong two-factor codes today for '{$u['username']}' (#{$userId}); code entry is locked until tomorrow.");
        try {
            (new NotificationService($this->conn))->notify((int)$u['tenant_id'], $userId, 'two_factor_lock', 'danger', 'Two-factor sign-in locked for today',
                "{$limit} wrong two-factor codes were entered for your account today. Code entry is locked until tomorrow. If this was not you, change your password now and tell your administrator.",
                null, 'two_factor_lock:' . $userId . ':' . date('Y-m-d'));
        } catch (\Throwable $e) {
            error_log('[notifications] ' . $e->getMessage());
        }
    }

    /* ---------------------------------------------------------------- removal, reset, exemption */

    /** Turns two-factor off (enrolment and backup codes). An exemption is kept. */
    public function disable(int $userId): void
    {
        $this->run("UPDATE user_two_factor SET secret = NULL, enabled_at = NULL, last_step = 0, fail_day = NULL, fail_count = 0 WHERE user_id = ?", 'i', $userId);
        $this->run("DELETE FROM user_two_factor_codes WHERE user_id = ?", 'i', $userId);
        $who = 'uid:' . $userId;
        $this->run("DELETE FROM auth_attempts WHERE scope = 'two_factor' AND identifier = ?", 's', $who);
    }

    /** For a user who is being deleted. */
    public function deleteUser(int $userId): void
    {
        // Not through run(): a database without these tables yet must still be able to delete users.
        foreach (['user_two_factor', 'user_two_factor_codes'] as $t) {
            $this->conn->query("DELETE FROM {$t} WHERE user_id = " . $userId);
        }
    }

    /** Why this user may not reset that one, or null when they may. @param string[] $actorPermissions */
    public function resetRefusal(int $actorId, array $actorPermissions, int $targetId): ?string
    {
        $actor = $this->user($actorId);
        $target = $this->user($targetId);
        if (!$actor || !$target) {
            return 'That user was not found.';
        }
        if ($actorId === $targetId) {
            return 'Use "Two-factor sign-in" on your own account for yourself.';
        }
        if ((int)$actor['type'] !== 1) {
            if (!in_array('users_manage', $actorPermissions, true)) {
                return "You don't have permission to manage system users.";
            }
            if ((int)$target['type'] === 1 || (int)$target['tenant_id'] !== (int)$actor['tenant_id']) {
                return 'You are not allowed to reset that user.';
            }
            if (array_diff($this->rolePermissions($target) ?? Permissions::DEFAULT_STAFF, $actorPermissions)) {
                return 'That user has access you do not have yourself. Ask your service provider to reset it.';
            }
        }
        return null;
    }

    /**
     * Clear someone else's enrolment (lost phone). A super administrator may do it for anyone; a company administrator
     * only for a non-super login of their own company that holds nothing they do not hold themselves.
     *
     * @param string[] $actorPermissions what the acting user's role grants
     * @return array{ok:bool,msg:string}
     */
    public function adminReset(int $actorId, array $actorPermissions, int $targetId): array
    {
        $why = $this->resetRefusal($actorId, $actorPermissions, $targetId);
        if ($why !== null) {
            return ['ok' => false, 'msg' => $why];
        }
        $target = $this->user($targetId);
        $this->disable($targetId);
        $this->audit((int)$target['tenant_id'], $actorId, 'Two-Factor Reset', "Two-factor sign-in reset for '{$target['username']}' (#{$targetId}).");
        return ['ok' => true, 'msg' => 'Two-factor sign-in has been reset for this user.'];
    }

    /** Exempt a login (the FRCS demo login) from the prompt. Super administrators only, and never for one. @return array{ok:bool,msg:string} */
    public function setExempt(int $actorId, int $targetId, bool $exempt): array
    {
        if ((int)($this->user($actorId)['type'] ?? 0) !== 1) {
            return ['ok' => false, 'msg' => 'Only a super administrator can change two-factor exemptions.'];
        }
        $target = $this->user($targetId);
        if (!$target) {
            return ['ok' => false, 'msg' => 'That user was not found.'];
        }
        if ($exempt && (int)$target['type'] === 1) {
            return ['ok' => false, 'msg' => 'A super administrator account cannot be exempt from two-factor sign-in.'];
        }
        $flag = $exempt ? 1 : 0;
        $this->run("INSERT INTO user_two_factor (user_id, exempt, exempt_by, exempt_at) VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE exempt = VALUES(exempt), exempt_by = VALUES(exempt_by), exempt_at = NOW()", 'iii', $targetId, $flag, $actorId);
        $this->audit((int)$target['tenant_id'], $actorId, $exempt ? 'Two-Factor Exemption Set' : 'Two-Factor Exemption Removed',
            ($exempt ? 'Exempted' : 'Removed the exemption of') . " '{$target['username']}' (#{$targetId}) from two-factor sign-in.");
        return ['ok' => true, 'msg' => $exempt ? 'This user is now exempt from two-factor sign-in.' : 'The exemption has been removed.'];
    }

    /** An exemption was given to a login as it was: once someone else changes its sign-in details or access, it ends. */
    public function revokeExemption(int $userId, int $actorId): void
    {
        $u = $this->user($userId);
        if (!$u || (int)($this->row($userId)['exempt'] ?? 0) !== 1) {
            return;
        }
        $this->run("UPDATE user_two_factor SET exempt = 0, exempt_by = ?, exempt_at = NOW() WHERE user_id = ?", 'ii', $actorId, $userId);
        $this->audit((int)$u['tenant_id'], $actorId, 'Two-Factor Exemption Removed',
            "Removed the exemption of '{$u['username']}' (#{$userId}) from two-factor sign-in: its username, password or access was changed.");
    }

    /** The same for everyone holding a role whose access changed. */
    public function revokeRoleExemptions(int $roleId, int $tenantId, int $actorId): void
    {
        $holders = $this->run("SELECT id FROM users WHERE role_id = ? AND tenant_id = ?", 'ii', $roleId, $tenantId)->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($holders as $h) {
            $this->revokeExemption((int)$h['id'], $actorId);
        }
    }

    /** Audit entry for a named company: during the second step nobody is signed in yet, so the session cannot say. */
    public function audit(int $tenantId, ?int $userId, string $action, string $details): void
    {
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 64);
        $module = 'Authentication';
        $this->run("INSERT INTO audit_logs (tenant_id, user_id, action, module, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)",
            'iissss', $tenantId, $userId, $action, $module, $details, $ip);
    }

    /* ---------------------------------------------------------------- the half-finished sign-in, kept in the session */

    /**
     * Remember who gave the right password: it is not a signed-in session. $step is 'verify' (enter a code), 'enrol'
     * (set it up) or 'codes' (set up, backup codes still to be saved).
     */
    public static function startPending(string $key, int $userId, string $passwordHash, string $step = 'verify'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $pv = EmployeePortalService::passwordVersion($passwordHash);
        // The same person signing in again in this browser is shown the same key, so their app keeps one entry.
        $s = $_SESSION['2fa_setup'] ?? null;
        if (is_array($s) && (int)($s['uid'] ?? 0) === $userId && ($s['pv'] ?? null) === $pv && (int)($s['expires'] ?? 0) >= time()) {
            $_SESSION['2fa_setup']['expires'] = time() + self::SETUP_SECONDS;
        } else {
            unset($_SESSION['2fa_setup']);
        }
        $_SESSION[$key] = ['uid' => $userId, 'step' => $step, 'at' => time(), 'expires' => time() + ($step === 'verify' ? self::PENDING_SECONDS : self::ENROL_SECONDS), 'pv' => $pv];
    }

    /** The user id of a pending sign-in that is still open and whose password has not changed since, or null. */
    public function pendingUser(string $key): ?int
    {
        $p = $_SESSION[$key] ?? null;
        if (!is_array($p) || empty($p['uid']) || (int)($p['expires'] ?? 0) < time()) {
            unset($_SESSION[$key]);
            return null;
        }
        $u = $this->user((int)$p['uid']);
        if (!$u || !hash_equals(EmployeePortalService::passwordVersion((string)$u['password']), (string)($p['pv'] ?? ''))) {
            unset($_SESSION[$key]);
            return null;
        }
        return (int)$p['uid'];
    }

    /** The secret being set up in this browser session; the same one until it is confirmed or goes stale. */
    public static function setupSecret(int $userId, bool $create = false): ?string
    {
        $s = $_SESSION['2fa_setup'] ?? null;
        if (is_array($s) && (int)($s['uid'] ?? 0) === $userId && (int)($s['expires'] ?? 0) >= time()) {
            return Crypto::decrypt((string)$s['secret']);
        }
        if (!$create) {
            return null;
        }
        $secret = Totp::newSecret();
        $p = $_SESSION['2fa_pending'] ?? null;
        $pv = is_array($p) && (int)($p['uid'] ?? 0) === $userId ? ($p['pv'] ?? null) : null;
        $_SESSION['2fa_setup'] = ['uid' => $userId, 'secret' => Crypto::encrypt($secret), 'pv' => $pv, 'expires' => time() + self::SETUP_SECONDS];
        return $secret;
    }

    /** Keep new backup codes (encrypted, in the session only) until the user says they have saved them. @param string[] $codes */
    public static function holdCodes(int $userId, string $passwordHash, array $codes): void
    {
        self::startPending('2fa_pending', $userId, $passwordHash, 'codes');
        unset($_SESSION['2fa_setup']);
        $_SESSION['2fa_pending']['codes'] = Crypto::encrypt((string)json_encode($codes));
    }

    /** @return string[]|null the codes still waiting to be saved by the half-signed-in user */
    public function heldCodes(): ?array
    {
        if (($_SESSION['2fa_pending']['step'] ?? '') !== 'codes' || $this->pendingUser('2fa_pending') === null) {
            return null;
        }
        $codes = json_decode(Crypto::decrypt((string)($_SESSION['2fa_pending']['codes'] ?? '')), true);
        return is_array($codes) ? $codes : null;
    }

    /** What the set-up screen shows. @return array{qr:string,key:string} */
    public static function setupView(string $secret, string $account, string $issuer): array
    {
        return ['qr' => Totp::qrDataUri(Totp::uri($secret, $account, $issuer !== '' ? $issuer : 'Nuvis ERPX')), 'key' => trim(chunk_split($secret, 4, ' '))];
    }

    private function run(string $sql, string $types, mixed ...$args): \mysqli_stmt
    {
        $st = $this->conn->prepare($sql);
        if (!$st || !$st->bind_param($types, ...$args) || !$st->execute()) {
            throw new \RuntimeException('Two-factor sign-in: the database could not answer (' . $this->conn->error . ').');
        }
        return $st;
    }
}
