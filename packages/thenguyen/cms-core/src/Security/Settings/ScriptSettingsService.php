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
 * Script Settings policy (protected class C): the only
 * writer of the existing `scripts.*` keys. An effective Super Administrator with
 * recent authentication only; the whole save is one serialized, audited
 * transaction (key names only, never script content). This protects the current
 * Script Settings behaviour; it is not the Script Settings UX program.
 */
final class ScriptSettingsService
{
    /** The existing script settings keys (the only keys this service writes). */
    public const KEYS = [
        'scripts.enabled', 'scripts.verifications', 'scripts.json_ld', 'scripts.head_inline',
        'scripts.footer_inline', 'scripts.embeds', 'scripts.head_external', 'scripts.footer_external',
    ];

    public function __construct(
        private readonly SettingsManager $settings,
        private readonly PermissionManager $permissions,
        private readonly SecurityAudit $audit,
    ) {}

    /**
     * @param  array<string, array{0: mixed, 1: string}>  $values  key => [value, type]
     */
    public function save(Authenticatable $actor, array $values): void
    {
        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($actor, $values): void {
                $this->permissions->flushResolutionCache();

                if (! $this->permissions->isSuperAdmin($actor)) {
                    $this->refuse($actor, 'not_super_admin', 'Only a Super Administrator can change script settings.');
                }

                if (! RecentAuthentication::isValidFor($actor)) {
                    $this->refuse($actor, 'reauth_required', 'Confirm your password first (recent authentication is required to change script settings).');
                }

                $unknown = array_diff(array_keys($values), self::KEYS);

                if ($unknown !== []) {
                    $this->refuse($actor, 'unknown_script_setting', 'Unknown script setting.');
                }

                foreach ($values as $key => [$value, $type]) {
                    $this->settings->writeProtected(ProtectedSettingGrant::issue(), $key, $value, $type, ['is_public' => false, 'autoload' => true]);
                }

                $this->audit->recordMutation('settings.scripts.update', SecurityActor::from($actor), 'setting', null, null, ['keys' => array_keys($values)]);
            });
        } catch (SecurityInvariantViolation $e) {
            $denial = $e->takePendingDenial();

            if ($denial !== null) {
                $this->audit->recordDenial($denial['action'], $denial['actor'], 'setting', null, $denial['reason']);
            }

            throw $e;
        }
    }

    private function refuse(Authenticatable $actor, string $reason, string $message): never
    {
        throw (new SecurityInvariantViolation($reason, $message))->withPendingDenial([
            'action' => 'settings.scripts.update',
            'actor' => SecurityActor::from($actor),
            'reason' => $reason,
        ]);
    }
}
