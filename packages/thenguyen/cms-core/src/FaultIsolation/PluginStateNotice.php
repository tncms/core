<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\Services\ExtensionManager;

/**
 * P09 G3 WP-A2 (TD-CORE-021): a read-only admin notice when configured-active plugins are not running, counted
 * per state so an administrator can tell an invalid identity from missing files or unmet requirements. Super
 * Administrators only (they alone run lifecycle actions), never in a recovery context, never throws, no paths,
 * and no action besides a link to Installed Plugins: showing it changes no lifecycle state.
 */
final class PluginStateNotice
{
    /** State => message with :count, in display order. */
    private const PARTS = [
        ExtensionManager::STATE_INVALID => ':count invalid manifest or identity',
        ExtensionManager::STATE_MISSING => ':count files missing',
        ExtensionManager::STATE_ACTIVATION_REQUIRED => ':count activation required (upgrade incomplete)',
        ExtensionManager::STATE_PROVIDER_MISSING => ':count provider missing',
        ExtensionManager::STATE_DEPENDENCY_SKIPPED => ':count requirements not met',
    ];

    public function message(?Authenticatable $user): ?string
    {
        try {
            if ($user === null || RecoveryContext::active() || ! app('cms.permission')->isSuperAdmin($user)) {
                return null;
            }

            $counts = array_count_values(array_filter(
                app('cms.extension')->configuredActiveStates(),
                static fn (string $state): bool => $state !== ExtensionManager::STATE_ACTIVE,
            ));

            if ($counts === []) {
                return null;
            }

            $parts = [];
            foreach (self::PARTS as $state => $text) {
                if (isset($counts[$state])) {
                    $parts[] = tn_trans($text, ['count' => $counts[$state]]);
                }
            }
            $other = array_sum(array_diff_key($counts, self::PARTS));
            if ($other > 0) {
                $parts[] = tn_trans(':count not running', ['count' => $other]);
            }

            return tn_trans(':count configured-active plugins are not running: :parts.', [
                'count' => array_sum($counts),
                'parts' => implode(', ', $parts),
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The rendered notice, or '' (a notice must not break the panel). */
    public function html(?Authenticatable $user): string
    {
        $notice = $this->message($user);

        try {
            return $notice === null ? '' : view('cms::extensions.plugin-state-notice', [
                'notice' => $notice,
                'url' => url(trim((string) config('cms.admin_path', 'admin'), '/').'/plugins'),
            ])->render();
        } catch (\Throwable) {
            return '';
        }
    }
}
