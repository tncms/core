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
    }
}
