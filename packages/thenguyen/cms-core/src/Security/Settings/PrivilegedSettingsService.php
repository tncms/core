<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Settings;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\Security\RecentAuthentication;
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
        $this->run($actor, $key, function () use ($key, $value, $type): void {
            $this->settings->writeProtected(ProtectedSettingGrant::issue(), $key, $value, $type, ['is_public' => false, 'autoload' => true]);
        });
    }

    public function forget(Authenticatable $actor, string $key): void
    {
        $this->run($actor, $key, function () use ($key): void {
            $this->settings->forgetProtected(ProtectedSettingGrant::issue(), $key);
        });
    }

    private function run(Authenticatable $actor, string $key, \Closure $write): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $key, $write): void {
                $this->permissions->flushResolutionCache();

                if (! $this->permissions->isSuperAdmin($actor)) {
                    $this->refuse($actor, $key, 'not_super_admin', 'Only a Super Administrator can change this setting.');
                }

                if (! RecentAuthentication::isValidFor($actor)) {
                    $this->refuse($actor, $key, 'reauth_required', 'Confirm your password first (recent authentication is required).');
                }

                $write();

                $this->audit->recordMutation('settings.privileged.update', SecurityActor::from($actor), 'setting', null, null, ['key' => ProtectedSettings::fold($key)]);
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
