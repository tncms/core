<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Settings;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\RememberedAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Services\PermissionManager;
use TheNguyen\CMS\Services\SettingsManager;

/**
 * The writer of privileged (class B) settings that
 * have no dedicated owner: the `auth.*` policy keys (registration enabled, e-mail
 * verification, session policy) and the reserved `security.*` group. An
 * effective Super Administrator with recent authentication only, serialized and
 * audited (key names only, never values). `mail.*` is owned by the mail settings
 * repository and `auth.default_role_id` by the registration role service.
 */
final class PrivilegedSettingsService
{
    public function __construct(
        private readonly SettingsManager $settings,
        private readonly PermissionManager $permissions,
        private readonly SecurityAudit $audit,
    ) {}

    public function set(Authenticatable $actor, string $key, mixed $value, ?string $type = null): void
    {
        self::assertNotRememberPolicy([$key]);

        $this->run($actor, $key, function () use ($key, $value, $type): void {
            self::assertFrontendDuration($key, $value, $type);
            $this->settings->writeProtected(ProtectedSettingGrant::issue(), $key, $value, $type, ['is_public' => false, 'autoload' => true]);
            $this->logFrontendRemember($key, $value);
        }, self::frontendDetails([$key => $value]));
    }

    /**
     * Several privileged keys in one serialized, audited change (all or nothing). $details are non-secret
     * policy values recorded with the key names (e.g. a session policy's new duration).
     *
     * @param  array<string, array{0: mixed, 1: string}>  $values  key => [value or a closure returning it, type]
     * @param  array<string, scalar|null>  $details
     */
    public function setMany(Authenticatable $actor, array $values, array $details = []): void
    {
        $keys = array_keys($values);
        self::assertNotRememberPolicy($keys);

        $this->run($actor, (string) ($keys[0] ?? ''), function () use ($values): void {
            foreach ($values as $key => [$value, $type]) {
                // A closure is evaluated inside the serialized transaction (a value derived from the current one).
                $value = $value instanceof \Closure ? $value() : $value;
                self::assertFrontendDuration($key, $value, $type);
                $this->settings->writeProtected(ProtectedSettingGrant::issue(), $key, $value, $type, ['is_public' => false, 'autoload' => true]);
                $this->logFrontendRemember($key, $value);
            }
        }, ['keys' => array_map(ProtectedSettings::fold(...), $keys)] + $details + self::frontendDetails(array_map(static fn (array $pair): mixed => $pair[0], $values)));
    }

    public function forget(Authenticatable $actor, string $key): void
    {
        self::assertNotRememberPolicy([$key]);

        $this->run($actor, $key, function () use ($key): void {
            $this->settings->forgetProtected(ProtectedSettingGrant::issue(), $key);
            $this->logFrontendRemember($key, RememberedAuthentication::frontendDefault());
        }, self::frontendDetails([$key => RememberedAuthentication::frontendDefault()]));
    }

    /**
     * A change of the frontend remember duration is logged in the same transaction, so that a later increase or
     * re-enable never revives a frontend grant that ended under it (as saveAdminPolicy() does for the admin policy).
     */
    private function logFrontendRemember(string $key, mixed $value): void
    {
        if (ProtectedSettings::fold($key) !== RememberedAuthentication::FRONTEND_KEY) {
            return;
        }

        $log = RememberedAuthentication::logWith(RememberedAuthentication::frontendMinutesOf($value), RememberedAuthentication::FRONTEND);
        $this->settings->writeProtected(ProtectedSettingGrant::issue(), RememberedAuthentication::FRONTEND_LOG_KEY, $log, 'json', ['is_public' => false, 'autoload' => true]);
    }

    /**
     * The frontend duration is a whole number of minutes stored as an integer: then the logged duration is exactly
     * the one the stored value gives (a mistyped value could store 0 while logging the default).
     */
    private static function assertFrontendDuration(string $key, mixed $value, ?string $type): void
    {
        if (ProtectedSettings::fold($key) === RememberedAuthentication::FRONTEND_KEY
            && ($type !== 'integer' || ! (is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) || (int) $value < 0)) {
            throw new ProtectedSettingException('protected_setting_value', 'The frontend remember duration must be a whole number of minutes (integer, 0 disables it).');
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int>
     */
    private static function frontendDetails(array $values): array
    {
        foreach ($values as $key => $value) {
            if (ProtectedSettings::fold((string) $key) === RememberedAuthentication::FRONTEND_KEY && ! $value instanceof \Closure) {
                return ['frontend_remember_minutes' => RememberedAuthentication::frontendMinutesOf($value)];
            }
        }

        return [];
    }

    /**
     * The remembered sign-in policy keys and logs are never written directly: the admin keys are owned by
     * RememberedAuthentication::saveAdminPolicy(), the frontend log is written only with the frontend duration.
     * Written any other way, a disabled-then-enabled policy could revive grants that had ended.
     *
     * @param  list<string>  $keys
     */
    private static function assertNotRememberPolicy(array $keys): void
    {
        if (\TheNguyen\CMS\Security\RememberedAuthentication::isSavingPolicy()) {
            return;
        }

        $owned = array_map(ProtectedSettings::fold(...), \TheNguyen\CMS\Security\RememberedAuthentication::POLICY_KEYS);

        foreach ($keys as $key) {
            if (in_array(ProtectedSettings::fold($key), $owned, true)) {
                throw new ProtectedSettingException('protected_setting_scope', 'The remembered sign-in policy is changed only through its own settings.');
            }
        }
    }

    private function run(Authenticatable $actor, string $key, \Closure $write, array $details = []): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $key, $write, $details): void {
                $this->permissions->flushResolutionCache();

                if (! $this->permissions->isSuperAdmin($actor)) {
                    $this->refuse($actor, $key, 'not_super_admin', 'Only a Super Administrator can change this setting.');
                }

                if (! RecentAuthentication::isValidFor($actor)) {
                    $this->refuse($actor, $key, 'reauth_required', 'Confirm your password first (recent authentication is required).');
                }

                $write();

                $this->audit->recordMutation('settings.privileged.update', SecurityActor::from($actor), 'setting', null, null, ['key' => ProtectedSettings::fold($key)] + $details);
            });
        } catch (SecurityInvariantViolation $e) {
            $denial = $e->takePendingDenial();

            if ($denial !== null) {
                $this->audit->recordDenial($denial['action'], $denial['actor'], 'setting', null, $denial['reason']);
            }

            throw $e;
        }
    }

    private function refuse(Authenticatable $actor, string $key, string $reason, string $message): never
    {
        throw (new SecurityInvariantViolation($reason, $message))->withPendingDenial([
            'action' => 'settings.privileged.update',
            'actor' => SecurityActor::from($actor),
            'reason' => $reason,
        ]);
    }
}
