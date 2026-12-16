<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

use Illuminate\Support\Str;

/**
 * The plugin slug rules shared by install, discovery and the identities Core derives from a slug.
 *
 * The slug itself is the canonical identity and is never normalized. Core derives one non-unique
 * identity from it: the PHP namespace `Plugins\{Str::studly(slug)}\`. Studly casing drops `-` and `_`,
 * and PHP class names are case-insensitive, so `acme-crm`, `acme_crm` and `acmecrm` all name the same
 * classes. Two plugins with the same key can coexist only while at most one of them uses that namespace.
 */
final class PluginIdentity
{
    /** The documented install grammar: lowercase letters, digits, hyphens and underscores. */
    public const GRAMMAR = '/^[a-z0-9][a-z0-9_-]*$/D';

    /** Longest slug a new installation may use; every slug-keyed consumer already caps at 64. */
    public const MAX_LENGTH = 64;

    /** A reference to a plugin (owner, dependency, view namespace): the grammar within MAX_LENGTH. */
    public const REFERENCE = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';

    public static function isWellFormed(string $slug): bool
    {
        return preg_match(self::GRAMMAR, $slug) === 1;
    }

    public static function phpNamespace(string $slug): string
    {
        return 'Plugins\\'.Str::studly($slug).'\\';
    }

    /** Equal keys name the same PHP classes. */
    public static function phpNamespaceKey(string $slug): string
    {
        return strtolower(Str::studly($slug));
    }

    /** Lifecycle lock name shared by every slug with this namespace key. */
    public static function phpNamespaceLock(string $slug): string
    {
        return '#php-namespace:'.self::phpNamespaceKey($slug);
    }

    /** Whether an installed plugin ships or names PHP classes: a `src/` directory or a declared class. */
    public static function usesPhpNamespace(Plugin $plugin): bool
    {
        return $plugin->providers !== []
            || ($plugin->uninstaller ?? '') !== ''
            || $plugin->filamentResources !== []
            || $plugin->filamentPages !== []
            || is_dir($plugin->srcPath());
    }

    /**
     * The same test for a package that is not installed yet.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function manifestUsesPhpNamespace(string $root, array $manifest): bool
    {
        $filament = is_array($manifest['filament'] ?? null) ? $manifest['filament'] : [];

        return ! empty($manifest['providers'])
            || (is_string($manifest['uninstall'] ?? null) && trim($manifest['uninstall']) !== '')
            || ! empty($filament['resources'])
            || ! empty($filament['pages'])
            || is_dir($root.DIRECTORY_SEPARATOR.'src');
    }

    /**
     * The other plugins that use the same PHP namespace, sorted. Empty when $usesPhp is false.
     *
     * @param  iterable<Plugin>  $others
     * @return list<string>
     */
    public static function phpNamespaceConflicts(string $slug, bool $usesPhp, iterable $others): array
    {
        if (! $usesPhp) {
            return [];
        }

        $key = self::phpNamespaceKey($slug);
        $conflicts = [];

        foreach ($others as $other) {
            if ($other->slug !== $slug && self::phpNamespaceKey($other->slug) === $key && self::usesPhpNamespace($other)) {
                $conflicts[] = $other->slug;
            }
        }

        sort($conflicts);

        return $conflicts;
    }

    /**
     * Why a discovered folder is not a valid plugin identity, or null.
     */
    public static function discoveryError(string $directory, string $slug): ?string
    {
        if (! self::isWellFormed($slug)) {
            return 'The manifest slug is outside the plugin slug grammar (lowercase letters, numbers, hyphens, underscores).';
        }

        // The installer creates the folder from the slug. Windows folders are case-insensitive, so there the
        // folder only has to match regardless of case (as findPlugin() would find it); elsewhere exactly.
        if ((DIRECTORY_SEPARATOR === '\\' ? strtolower($directory) : $directory) !== $slug) {
            return 'The manifest slug does not match the plugin folder name.';
        }

        return null;
    }
}
