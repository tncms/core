<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Settings;

/**
 * The package-internal writer token for protected
 * (class B/C) settings. A grant is issued only to an owning service class and
 * covers only that owner's keys; it is not a generic `trusted=true` bypass, not
 * derived from request, session, settings or Livewire state, and a Super
 * Administrator using a generic settings path never holds one.
 *
 * The owner is the class whose method calls {@see issue()}. Each owning service
 * authorizes the operation (actor, recent authentication, lifecycle invariants)
 * before it issues a grant. Trust boundary: installed PHP and database operators
 * are outside the application boundary and are not sandboxed (10 R-T2).
 */
final class ProtectedSettingGrant
{
    /**
     * Owning service => keys it may write. A trailing ".*" covers a whole group.
     *
     * @var array<class-string, list<string>>
     */
    private const OWNERS = [
        \TheNguyen\CMS\Services\ExtensionManager::class => ['extensions.active_plugins', 'extensions.activation_records'],
        \TheNguyen\CMS\Services\PluginInstallationGuard::class => ['extensions.install_errors'],
        \TheNguyen\CMS\Services\PluginLifecycleManager::class => ['extensions.permission_sync_pending'],
        \TheNguyen\CMS\Services\ThemeManager::class => ['theme.active', 'extensions.theme_activation_record'],
        \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials::class => ['extensions.recovery_credentials'],
        \TheNguyen\CMS\FaultIsolation\Recovery\RecoverySessions::class => ['extensions.recovery_session'],
        \TheNguyen\CMS\Security\AdminAuth\AdminAuthGate::class => ['extensions.admin_auth_enrolled'],
        \TheNguyen\CMS\Mail\MailSettingsRepository::class => ['mail.*'],
        \TheNguyen\CMS\Security\Settings\PrivilegedSettingsService::class => ['auth.*', 'security.*'],
        \TheNguyen\CMS\Security\Registration\RegistrationRoleService::class => ['auth.default_role_id'],
        \TheNguyen\CMS\Security\Settings\ScriptSettingsService::class => ['scripts.*'],
        // Install/seed defaults, written only when the key is absent.
        \TheNguyen\CMS\Database\Seeders\CmsSettingsSeeder::class => ['theme.active', 'auth.*'],
    ];

    /** Keys a privileged-settings grant never covers (they have their own owner). */
    private const EXCLUDED = [
        \TheNguyen\CMS\Security\Settings\PrivilegedSettingsService::class => ['auth.default_role_id'],
    ];

    private function __construct(private readonly string $owner) {}

    /**
     * Issue a grant to the calling owner service.
     *
     * @throws ProtectedSettingException when the caller owns no protected key
     */
    public static function issue(): self
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = $frames[1]['class'] ?? null;

        if (! is_string($caller) || ! isset(self::OWNERS[$caller])) {
            throw new ProtectedSettingException('protected_setting_owner', 'Only the owning Core service can write protected settings.');
        }

        return new self($caller);
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function covers(string $key): bool
    {
        $folded = ProtectedSettings::fold($key);

        if (in_array($folded, self::EXCLUDED[$this->owner] ?? [], true)) {
            return false;
        }

        foreach (self::OWNERS[$this->owner] as $pattern) {
            if (str_ends_with($pattern, '.*') ? str_starts_with($folded, substr($pattern, 0, -1)) : $folded === $pattern) {
                return true;
            }
        }

        return false;
    }

    public function __clone()
    {
        throw new ProtectedSettingException('protected_setting_owner', 'A protected-setting grant cannot be copied.');
    }

    public function __serialize(): array
    {
        throw new ProtectedSettingException('protected_setting_owner', 'A protected-setting grant cannot be serialized.');
    }
}
