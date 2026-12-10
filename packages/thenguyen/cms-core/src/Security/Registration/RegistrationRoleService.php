<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Registration;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use TheNguyen\CMS\Services\PermissionManager;
use TheNguyen\CMS\Services\SettingsManager;

/**
 * The owner of `auth.default_role_id` and
 * of the role a public registration receives.
 *
 * Checked at every boundary:
 * - configuration: {@see configure()} (Super Administrator + recent authentication,
 *   serialized, audited) persists only an eligible role;
 * - role mutation: {@see mutationRefusal()} is consulted by the role
 *   definition authority inside the same serialized transaction;
 * - consumption: {@see resolveForRegistration()} re-validates immediately before
 *   the role is assigned, inside the privileged-identity lock, so a concurrent
 *   role or flag change is either fully before or fully after it.
 *
 * Fallback: `subscriber` only when it is itself eligible; otherwise registration
 * is refused. No role is ever created and no unsafe role is ever granted.
 */
final class RegistrationRoleService
{
    public const KEY = 'auth.default_role_id';

    public const FALLBACK_SLUG = 'subscriber';

    public const UNAVAILABLE = 'registration.unavailable';

    public function __construct(
        private readonly SettingsManager $settings,
        private readonly PermissionManager $permissions,
        private readonly SecurityAudit $audit,
    ) {}

    private function policy(): RegistrationRolePolicy
    {
        return new RegistrationRolePolicy($this->permissions);
    }

    /** The configured candidate (setting over config, then the extension filter), unvalidated. */
    public function configuredRoleId(): ?int
    {
        $configured = apply_filters('cms.auth.default_role_id', $this->settings->get(self::KEY, config('cms.auth.default_role_id')));

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : null;
    }

    /**
     * The binding decision runs under the serialized lock and must see the
     * configuration committed before it, not the settings cache this process loaded
     * earlier (which another process's reconfiguration has not invalidated here).
     */
    private function committedConfiguredRoleId(): ?int
    {
        [$group, $name] = explode('.', self::KEY, 2);
        $row = DB::table('cms_settings')->where('group', $group)->where('key', $name)->first(['value']);
        $configured = apply_filters('cms.auth.default_role_id', $row !== null ? $row->value : config('cms.auth.default_role_id'));

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : null;
    }

    /**
     * The eligible role a registration would receive now, or null when none.
     * Read-only; the binding decision is {@see resolveForRegistration()}.
     */
    public function effectiveRoleId(): ?int
    {
        $this->permissions->flushResolutionCache();
        $configured = $this->configuredRoleId();

        if ($configured !== null && $this->policy()->refusal($configured) === null) {
            return $configured;
        }

        $fallback = $this->fallbackRoleId();

        return $fallback !== null && $this->policy()->refusal($fallback) === null ? $fallback : null;
    }

    /**
     * Resolve the role for a new public account. Must run inside the
     * privileged-identity serialized transaction (it takes no lock itself).
     *
     * @throws SecurityInvariantViolation (registration.unavailable) when no eligible role exists
     */
    public function resolveForRegistration(): int
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Registration role resolution must run inside the registration transaction.');
        }

        $this->permissions->flushResolutionCache();
        $configured = $this->committedConfiguredRoleId();

        if ($configured !== null) {
            $refusal = $this->policy()->refusal($configured);

            if ($refusal === null) {
                return $configured;
            }

            $this->audit->recordDenial('registration.default_role', SecurityActor::guest(), 'role', $configured, $refusal);
        }

        $fallback = $this->fallbackRoleId();

        if ($fallback !== null && $this->policy()->refusal($fallback) === null) {
            return $fallback;
        }

        throw (new SecurityInvariantViolation(self::UNAVAILABLE, 'Registration is currently unavailable.'))->withPendingDenial([
            'action' => 'registration.unavailable',
            'actor' => SecurityActor::guest(),
            'target_id' => $configured ?? $fallback,
            'reason' => $fallback === null ? RegistrationRolePolicy::ROLE_MISSING : (string) $this->policy()->refusal($fallback),
        ]);
    }

    /**
     * The registration role and the registration toggle are one
     * configuration. Both are written, authorized and audited inside one serialized transaction, so a
     * failure at either stage leaves neither saved (refusals are still audited durably).
     */
    public function configureRegistration(Authenticatable $actor, ?int $roleId, bool $enabled): void
    {
        SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $roleId, $enabled): void {
            $this->configure($actor, $roleId);
            app(\TheNguyen\CMS\Security\Settings\PrivilegedSettingsService::class)->set($actor, 'auth.registration_enabled', $enabled, 'boolean');
        });
    }

    /**
     * Configure the public-registration role (null = use the eligible fallback).
     */
    public function configure(Authenticatable $actor, ?int $roleId): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $roleId): void {
                $this->permissions->flushResolutionCache();

                if (! $this->permissions->isSuperAdmin($actor)) {
                    $this->refuse($actor, $roleId, 'not_super_admin', 'Only a Super Administrator can choose the registration role.');
                }

                if (! RecentAuthentication::isValidFor($actor)) {
                    $this->refuse($actor, $roleId, 'reauth_required', 'Confirm your password first (recent authentication is required).');
                }

                if ($roleId !== null && ($reason = $this->policy()->refusal($roleId)) !== null) {
                    $this->refuse($actor, $roleId, $reason, 'This role cannot receive public registrations ('.$reason.').');
                }

                $before = $this->settings->get(self::KEY);

                if ($roleId === null) {
                    $this->settings->forgetProtected(ProtectedSettingGrant::issue(), self::KEY);
                } else {
                    $this->settings->writeProtected(ProtectedSettingGrant::issue(), self::KEY, $roleId, 'integer', [
                        'is_public' => false,
                        'autoload' => true,
                        'description' => 'Role id assigned to new registrations',
                    ]);
                }

                $this->audit->recordMutation('settings.registration_role.update', SecurityActor::from($actor), 'role', $roleId, ['role_id' => $before], ['role_id' => $roleId]);
            });
        } catch (SecurityInvariantViolation $e) {
            $denial = $e->takePendingDenial();

            if ($denial !== null) {
                $this->audit->recordDenial($denial['action'], $denial['actor'], 'role', $denial['target_id'], $denial['reason']);
            }

            throw $e;
        }
    }

    /**
     * Called by the role-definition authority inside its serialized transaction,
     * after the change is applied and before it commits. Returns why the change
     * must be refused, or null: a change that turns the configured registration
     * role from eligible into ineligible (or deletes it) is refused; choose
     * another registration role first.
     */
    public function mutationRefusal(int $roleId, bool $eligibleBefore, bool $deleting = false): ?string
    {
        if ($this->configuredRoleId() !== $roleId || ! $eligibleBefore) {
            return null;
        }

        return $deleting || $this->policy()->refusal($roleId) !== null ? 'registration_role_in_use' : null;
    }

    public function isEligible(int $roleId): bool
    {
        return $this->policy()->refusal($roleId) === null;
    }

    private function fallbackRoleId(): ?int
    {
        $id = Role::query()->where('slug', self::FALLBACK_SLUG)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function refuse(Authenticatable $actor, ?int $roleId, string $reason, string $message): never
    {
        throw (new SecurityInvariantViolation($reason, $message))->withPendingDenial([
            'action' => 'settings.registration_role.update',
            'actor' => SecurityActor::from($actor),
            'target_id' => $roleId,
            'reason' => $reason,
        ]);
    }
}
