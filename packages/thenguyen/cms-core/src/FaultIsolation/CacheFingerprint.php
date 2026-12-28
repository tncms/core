<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext;
use TheNguyen\CMS\Support\Plugin;
use Throwable;

/**
 * Route/config cache integrity (Fault Isolation §6, ROUTE-INTEGRITY R3, AR-13).
 *
 * F = hash(sorted eligible plugins with version + manifest hash, effective theme slug +
 * version + record, Core version, recovery-context flag). Core records F next to a route or
 * config cache when `route:cache`, `config:cache` or `optimize` finishes (written AFTER the
 * cache: fail-safe). At boot a route cache is used only if its recorded F equals the current
 * F (decided through the `routes.cached` binding before Core's first loadRoutesFrom); a
 * mismatching config cache is surfaced as stale (it was loaded before any provider and is
 * data). A recovery context never uses a route cache.
 */
final class CacheFingerprint
{
    public const SUFFIX = '.tncms-fingerprint';

    private static ?bool $configStale = null;

    public static function fileFor(string $cachePath): string
    {
        return $cachePath.self::SUFFIX;
    }

    public static function current(): string
    {
        $extensions = app('cms.extension');
        $plugins = array_map(
            static fn (Plugin $p): string => $p->slug.'@'.$p->version.'#'.ActivationRecord::manifestHash($p->path.DIRECTORY_SEPARATOR.'plugin.json'),
            $extensions->bootPlan()->plugins,
        );
        sort($plugins);
        $theme = app('cms.theme')->active();

        return hash('sha256', (string) json_encode([
            'plugins' => $plugins,
            'theme' => $theme === null ? null : $theme->slug.'@'.$theme->version.'#'.hash('sha256', (string) json_encode(app('cms.theme')->activationRecord())),
            'core' => \TheNguyen\CMS\Support\CmsInfo::version(),
            'recovery' => RecoveryContext::active(),
        ]));
    }

    public static function matches(string $cachePath): bool
    {
        $file = self::fileFor($cachePath);

        try {
            return is_file($file) && hash_equals(trim((string) file_get_contents($file)), self::current());
        } catch (Throwable) {
            return false; // failure direction: do not use the cache
        }
    }

    public static function record(string $cachePath): void
    {
        if (is_file($cachePath)) {
            @file_put_contents(self::fileFor($cachePath), self::current(), LOCK_EX);
        }
    }

    /** Whether the loaded configuration cache was built for another extension state. */
    public static function configStale(): bool
    {
        if (self::$configStale === null) {
            $app = app();
            self::$configStale = $app->configurationIsCached() && ! self::matches($app->getCachedConfigPath());
        }

        return self::$configStale;
    }

    /** @internal tests */
    public static function resetForTesting(): void
    {
        self::$configStale = null;
    }
}
