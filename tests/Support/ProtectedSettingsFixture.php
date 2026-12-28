<?php

declare(strict_types=1);

namespace Tests\Support;

use TheNguyen\CMS\Services\SettingsManager;

/**
 * Tests that need protected state as a precondition
 * (an active theme or plugin list, an auth policy flag) seed it as an
 * infrastructure operator would, outside the application boundary. It uses the
 * settings manager's own storage step so encoding and cache invalidation are the
 * production ones. It is a fixture, never an application path; the boundary
 * itself is covered by Tests\Feature\Security\C\ProtectedSettingsBoundaryTest.
 */
final class ProtectedSettingsFixture
{
    /**
     * @param  array{is_public?: bool, autoload?: bool, description?: string|null}  $options
     */
    public static function set(string $key, mixed $value, ?string $type = null, array $options = []): void
    {
        $manager = app('cms.settings');
        (new \ReflectionMethod(SettingsManager::class, 'write'))->invoke($manager, $key, $value, $type, $options);

        // An operator seeding "this extension is active" also seeds what the activation lifecycle
        // would have recorded (Fault Isolation §5.1), for the extensions present on disk now.
        if ($key === 'extensions.active_plugins' && is_array($value)) {
            self::recordPlugins(array_values(array_filter($value, 'is_string')));
        } elseif ($key === 'theme.active' && is_string($value)) {
            self::recordTheme($value);
        }
    }

    /**
     * Seed activation records for these plugins as the lifecycle would write them (discovered
     * plugins only; an absent folder gets none, exactly like the verified backfill).
     *
     * @param  list<string>  $slugs
     */
    public static function recordPlugins(array $slugs): void
    {
        $extensions = app('cms.extension');
        $extensions->flushRegistry();
        $records = settings()->readCommitted('extensions.activation_records', []);
        $records = is_array($records) ? $records : [];

        foreach ($slugs as $slug) {
            $plugin = $extensions->findPlugin($slug);

            if ($plugin !== null) {
                $records[$slug] = \TheNguyen\CMS\FaultIsolation\ActivationRecord::make($plugin->version, $plugin->path.DIRECTORY_SEPARATOR.'plugin.json', 'fixture');
            }
        }

        (new \ReflectionMethod(SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.activation_records', $records, 'array', ['autoload' => true, 'is_public' => false]);
    }

    public static function recordTheme(string $slug): void
    {
        $themes = app('cms.theme');
        $themes->flushRegistry();
        $theme = $themes->find($slug);

        if ($theme !== null) {
            (new \ReflectionMethod(SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.theme_activation_record', ['slug' => $slug] + \TheNguyen\CMS\FaultIsolation\ActivationRecord::make($theme->version, $theme->path.DIRECTORY_SEPARATOR.'theme.json', 'fixture'), 'array', ['autoload' => true, 'is_public' => false]);
            $themes->flushRegistry();
        }
    }
}
