<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Settings;

use Illuminate\Support\Str;

/**
 * The Core-owned classification of settings keys.
 *
 * - ordinary (A): written through SettingsManager::set by legitimate callers;
 * - privileged (B): auth policy, mail transport and credentials, security state;
 *   written only by their owning service after an effective Super Administrator
 *   with recent authentication;
 * - system-owned (C): extension/theme lifecycle state, the registration role and
 *   script settings; written only by the owning service after its own invariants.
 *
 * Classification folds the key at least as aggressively as a case-, accent- and
 * pad-space-insensitive database collation (MySQL/MariaDB *_ci), so
 * "Extensions .Active_Plugins " is classified like "extensions.active_plugins".
 */
final class ProtectedSettings
{
    public const ORDINARY = 'ordinary';

    public const PRIVILEGED = 'privileged';

    public const SYSTEM = 'system';

    /** Whole groups owned by a system workflow (class C). */
    private const SYSTEM_GROUPS = ['extensions', 'scripts'];

    /** Individual system-owned keys (class C). */
    private const SYSTEM_KEYS = ['theme.active', 'auth.default_role_id'];

    /** Privileged groups (class B). */
    private const PRIVILEGED_GROUPS = ['auth', 'mail', 'security'];

    public static function classOf(string $key): string
    {
        // Leading dots never name a different group: `.extensions.x` is stored
        // with an empty group and read back as `extensions.x` (Setting::fullKey).
        $folded = ltrim(self::fold($key), '.');
        $group = str_contains($folded, '.') ? explode('.', $folded, 2)[0] : '';

        if (in_array($folded, self::SYSTEM_KEYS, true) || in_array($group, self::SYSTEM_GROUPS, true)) {
            return self::SYSTEM;
        }

        if (in_array($group, self::PRIVILEGED_GROUPS, true)) {
            return self::PRIVILEGED;
        }

        return self::ORDINARY;
    }

    public static function isProtected(string $key): bool
    {
        return self::classOf($key) !== self::ORDINARY;
    }

    /**
     * The comparison form of a key: transliterated to ASCII (accents and
     * ignorable characters folded away), lower case, with every whitespace and
     * control character removed. Stricter than any collation, so it fails closed.
     */
    public static function fold(string $key): string
    {
        return strtolower((string) preg_replace('/[\s\x00-\x1F\x7F]+/', '', Str::ascii($key)));
    }
}
