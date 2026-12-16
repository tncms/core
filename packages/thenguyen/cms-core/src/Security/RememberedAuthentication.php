<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Auth\Recaller;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Cookie\CookieJar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Remembered authentication policy ("Remember me").
 *
 * Laravel's remember cookie has a 400-day browser lifetime and no server-side expiry.
 * Core adds a grant cookie, issued only at a password sign-in with "Remember me".
 * It is encrypted and authenticated by EncryptCookies (APP_KEY, cookie-name-bound
 * prefix) and bound to the account, the guard, the remember-token generation, the
 * security revision, the sign-in surface, the issue time and a fixed absolute
 * expiry. The guard ({@see RememberPolicyGuard}) restores a login from the remember
 * cookie only while a matching grant is within its deadline. The grant is never
 * re-issued on use, so remembered authentication never slides.
 *
 * Deadline = min(expiry at issue, issue + current duration, issue + every duration
 * the surface's policy had since issue); a disabled (0) policy at any time since
 * issue ends it. A reduction applies to existing grants; an increase never
 * lengthens them, and a grant that ended never becomes valid again. Each surface
 * keeps its own change log: the admin one is written by saveAdminPolicy(), the
 * frontend one by PrivilegedSettingsService with every change of the frontend
 * duration. An account that can use the admin panel is also held to the admin log.
 */
final class RememberedAuthentication
{
    public const COOKIE = 'tncms_remember_grant';

    /** Session data of a session restored from a grant: ['iat', 'exp', 's']. */
    public const SESSION_KEY = 'tncms_remembered';

    public const ADMIN = 'admin';

    public const FRONTEND = 'frontend';

    /** Durations offered in the admin settings, in days. */
    public const CHOICES_DAYS = [1, 3, 7, 14, 30];

    public const DEFAULT_MINUTES = 10080;

    public const MAX_MINUTES = 43200;

    /** Laravel's own remember lifetime (400 days): the frontend setting is never stretched beyond what it was. */
    public const FRONTEND_MAX_MINUTES = 576000;

    /** Admin policy changes since they were saved: list of [timestamp, minutes] (0 = disabled). */
    public const LOG_KEY = 'auth.admin_remember_policy_log';

    /** Frontend duration changes since they were made through PrivilegedSettingsService: list of [timestamp, minutes]. */
    public const FRONTEND_LOG_KEY = 'auth.frontend_remember_policy_log';

    /** The frontend duration (no UI); every supported write also appends to FRONTEND_LOG_KEY. */
    public const FRONTEND_KEY = 'auth.frontend_remember_lifetime_minutes';

    /**
     * Never written directly: the admin keys only by saveAdminPolicy(), the frontend log only together with the
     * frontend duration. A direct write could skip a log and revive ended grants.
     */
    public const POLICY_KEYS = ['auth.admin_remember_enabled', 'auth.admin_remember_lifetime_minutes', self::LOG_KEY, self::FRONTEND_LOG_KEY];

    private static string $surface = self::FRONTEND;

    private static bool $savingPolicy = false;

    public static function isSavingPolicy(): bool
    {
        return self::$savingPolicy;
    }

    /** Run a sign-in as an admin-panel sign-in (the grant records the surface). */
    public static function asAdminSignIn(\Closure $signIn): mixed
    {
        $previous = self::$surface;
        self::$surface = self::ADMIN;

        try {
            return $signIn();
        } finally {
            self::$surface = $previous;
        }
    }

    public static function adminEnabled(): bool
    {
        return (bool) settings('auth.admin_remember_enabled', config('cms.auth.admin_remember_enabled', true));
    }

    /** The admin duration in minutes. */
    public static function adminMinutes(): int
    {
        // A stored value counts only once a Super Administrator saved the policy: before that, every install
        // carries the seeded, never-enforced 30 days, and the default applies.
        $value = self::policyLog() === []
            ? config('cms.auth.admin_remember_lifetime_minutes', self::DEFAULT_MINUTES)
            : settings('auth.admin_remember_lifetime_minutes', self::DEFAULT_MINUTES);

        return self::clamp($value);
    }

    /** Minutes the surface's policy allows now; 0 when remembering is off. */
    public static function policyMinutes(string $surface): int
    {
        if ($surface === self::ADMIN) {
            return self::adminEnabled() ? self::adminMinutes() : 0;
        }

        return self::frontendMinutesOf(settings(self::FRONTEND_KEY, self::frontendDefault()));
    }

    /** The frontend duration a stored value stands for (as policyMinutes() reads it). */
    public static function frontendMinutesOf(mixed $value): int
    {
        return self::clamp($value, self::FRONTEND_MAX_MINUTES);
    }

    /** The frontend duration when no value is stored. */
    public static function frontendDefault(): mixed
    {
        return config('cms.auth.frontend_remember_lifetime_minutes', self::DEFAULT_MINUTES);
    }

    /** Minutes for this account: an account that can use the admin panel never gets more than the admin policy. */
    public static function effectiveMinutes(string $surface, Authenticatable $user): int
    {
        $minutes = self::policyMinutes($surface);

        if ($surface !== self::ADMIN && self::canUseAdmin($user)) {
            $minutes = min($minutes, self::policyMinutes(self::ADMIN));
        }

        return $minutes;
    }

    /** @return list<array{0: int, 1: int}> */
    public static function policyLog(bool $fresh = false, string $surface = self::ADMIN): array
    {
        $key = $surface === self::ADMIN ? self::LOG_KEY : self::FRONTEND_LOG_KEY;
        // Fresh: the stored row itself (inside the serialized write), not the cached autoload set.
        $log = $fresh
            ? \TheNguyen\CMS\Models\Setting::query()->where('group', 'auth')->where('key', substr($key, 5))->value('value')
            : settings($key, []);
        $log = is_string($log) ? json_decode($log, true) : $log;

        return is_array($log)
            ? array_values(array_filter($log, static fn ($entry): bool => is_array($entry) && is_int($entry[0] ?? null) && is_int($entry[1] ?? null)))
            : [];
    }

    /**
     * The policy log after a change to $minutes (0 = disabled). Entries older than the longest possible grant
     * can no longer affect one and are dropped.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function logWith(int $minutes, string $surface = self::ADMIN): array
    {
        $now = now()->getTimestamp();
        $longest = $surface === self::ADMIN ? self::MAX_MINUTES : self::FRONTEND_MAX_MINUTES;
        $kept = array_values(array_filter(self::policyLog(true, $surface), static fn (array $entry): bool => $entry[0] > $now - $longest * 60 - 86400));
        $kept[] = [$now, max(0, $minutes)];

        return $kept;
    }

    /**
     * Save the admin policy (Super Administrator with recent authentication, audited with its values). The
     * change is logged so that existing grants are held to every duration in effect since they were issued.
     *
     * @throws \InvalidArgumentException for a duration that is not offered
     * @throws SecurityInvariantViolation when the actor may not change it
     */
    public static function saveAdminPolicy(Authenticatable $actor, bool $enabled, int $days): void
    {
        if (! in_array($days, self::CHOICES_DAYS, true)) {
            throw new \InvalidArgumentException('Unsupported remember-me duration.');
        }

        $minutes = $days * 1440;

        self::$savingPolicy = true;

        try {
            self::writePolicy($actor, $enabled, $days, $minutes);
        } finally {
            self::$savingPolicy = false;
        }
    }

    private static function writePolicy(Authenticatable $actor, bool $enabled, int $days, int $minutes): void
    {
        app(\TheNguyen\CMS\Security\Settings\PrivilegedSettingsService::class)->setMany($actor, [
            'auth.admin_remember_enabled' => [$enabled, 'boolean'],
            'auth.admin_remember_lifetime_minutes' => [$minutes, 'integer'],
            self::LOG_KEY => [static fn (): array => self::logWith($enabled ? $minutes : 0), 'json'],
        ], ['remember_enabled' => $enabled, 'remember_days' => $days]);
    }

    /**
     * Queue the grant for a password sign-in with "Remember me". Returns the minutes it lasts, or 0 when the
     * policy does not allow remembering this account (no grant is queued).
     */
    public static function issue(CookieJar $jar, string $guard, Authenticatable $user): int
    {
        $minutes = self::effectiveMinutes(self::$surface, $user);

        if ($minutes <= 0 || ! is_string($user->getRememberToken()) || $user->getRememberToken() === '') {
            return 0;
        }

        $now = now()->getTimestamp();
        $jar->queue($jar->make(self::COOKIE, (string) json_encode([
            'v' => 1,
            'u' => (string) $user->getAuthIdentifier(),
            'g' => $guard,
            's' => self::$surface,
            'f' => self::fingerprint($user->getRememberToken()),
            'r' => self::revision($user),
            'iat' => $now,
            'exp' => $now + $minutes * 60,
        ]), $minutes));

        return $minutes;
    }

    /**
     * The request's grant when it authorizes restoring $recaller now, else null.
     *
     * @return array{iat: int, exp: int, s: string}|null
     */
    public static function grantFor(?Request $request, string $guard, Recaller $recaller, UserProvider $provider): ?array
    {
        $grant = self::decode($request);

        if ($grant === null
            || $grant['u'] !== (string) $recaller->id()
            || $grant['g'] !== $guard
            || ! hash_equals($grant['f'], self::fingerprint((string) $recaller->token()))) {
            return null;
        }

        $user = $provider->retrieveById($recaller->id());

        if ($user === null || $grant['r'] !== self::revision($user)) {
            return null;
        }

        $kept = ['iat' => $grant['iat'], 'exp' => $grant['exp'], 's' => $grant['s']];

        return now()->getTimestamp() < self::deadline($kept, $user) ? $kept : null;
    }

    /**
     * The moment a grant (or a session restored from it) ends for $user under the current policy.
     *
     * @param  array{iat: int, exp: int, s: string}  $grant
     */
    public static function deadline(array $grant, Authenticatable $user): int
    {
        $iat = $grant['iat'];
        $minutes = self::effectiveMinutes($grant['s'], $user);

        if ($minutes <= 0) {
            return $iat;
        }

        $deadline = min($grant['exp'], $iat + $minutes * 60);

        if ($grant['s'] === self::FRONTEND) {
            $deadline = self::heldToLog($deadline, $iat, self::FRONTEND);
        }

        if ($grant['s'] === self::ADMIN || self::canUseAdmin($user)) {
            $deadline = self::heldToLog($deadline, $iat, self::ADMIN);
        }

        return $deadline;
    }

    /** $deadline shortened to every duration the surface's policy had since $iat; $iat if it was disabled. */
    private static function heldToLog(int $deadline, int $iat, string $surface): int
    {
        foreach (self::policyLog(false, $surface) as [$at, $logged]) {
            if ($at >= $iat) {
                if ($logged <= 0) {
                    return $iat;
                }
                $deadline = min($deadline, $iat + $logged * 60);
            }
        }

        return $deadline;
    }

    /**
     * Until when the current admin request may recover from an ended session without a password: the deadline
     * of the restored session, or of this browser's grant for this account. Null when it cannot.
     */
    public static function recoverableUntil(Request $request, Authenticatable $user, string $guard = 'web'): ?int
    {
        $restored = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        if (self::isSessionGrant($restored)) {
            $deadline = self::deadline($restored, $user);

            return $deadline > now()->getTimestamp() ? $deadline : null;
        }

        $grant = self::decode($request);

        if ($grant === null || $grant['u'] !== (string) $user->getAuthIdentifier() || $grant['g'] !== $guard
            || ! hash_equals($grant['f'], self::fingerprint((string) $user->getRememberToken()))
            || $grant['r'] !== self::revision($user)) {
            return null;
        }

        $deadline = self::deadline(['iat' => $grant['iat'], 'exp' => $grant['exp'], 's' => $grant['s']], $user);

        return $deadline > now()->getTimestamp() ? $deadline : null;
    }

    public static function isSessionGrant(mixed $value): bool
    {
        return is_array($value) && is_int($value['iat'] ?? null) && is_int($value['exp'] ?? null)
            && in_array($value['s'] ?? null, [self::ADMIN, self::FRONTEND], true);
    }

    public static function canUseAdmin(Authenticatable $user): bool
    {
        try {
            if (method_exists($user, 'canAccessPanel')) {
                return (bool) $user->canAccessPanel(\Filament\Facades\Filament::getPanel('admin'));
            }
        } catch (Throwable) {
            // No admin panel registered: fall through to the permission.
        }

        return app('cms.permission')->isSuperAdmin($user) || cms_can('admin.access', $user);
    }

    /** @return array{v: int, u: string, g: string, s: string, f: string, r: int, iat: int, exp: int}|null */
    private static function decode(?Request $request): ?array
    {
        $raw = $request?->cookies->get(self::COOKIE);
        $grant = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($grant)
            || ($grant['v'] ?? null) !== 1
            || ! is_string($grant['u'] ?? null) || ! is_string($grant['g'] ?? null) || ! is_string($grant['f'] ?? null)
            || ! in_array($grant['s'] ?? null, [self::ADMIN, self::FRONTEND], true)
            || ! is_int($grant['r'] ?? null) || ! is_int($grant['iat'] ?? null) || ! is_int($grant['exp'] ?? null)
            || $grant['iat'] > now()->getTimestamp() + 60 || $grant['exp'] <= $grant['iat'] || $grant['exp'] - $grant['iat'] > self::FRONTEND_MAX_MINUTES * 60) {
            return null;
        }

        return $grant;
    }

    private static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The persisted security revision (0 before the column exists). */
    private static function revision(Authenticatable $user): int
    {
        if (! SecurityRevision::columnPresent()) {
            return 0;
        }

        return (int) DB::table('users')->where('id', $user->getAuthIdentifier())->value(SecurityRevision::COLUMN);
    }

    private static function clamp(mixed $minutes, int $max = self::MAX_MINUTES): int
    {
        $minutes = is_numeric($minutes) ? (int) $minutes : self::DEFAULT_MINUTES;

        return $minutes <= 0 ? 0 : min($minutes, $max);
    }
}
