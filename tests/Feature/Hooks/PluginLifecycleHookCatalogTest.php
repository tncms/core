<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use Tests\TestCase;

/**
 * PluginLifecycleManager fires `cms.plugin.before_activate`,
 * `after_activate`, `before_deactivate` and `after_deactivate`, but the hook catalogue (hook_definitions())
 * did not list them. Only hooks that really fire are catalogued. The plugin uninstall lifecycle
 * made Core fire `before_uninstall`/`after_uninstall`, so they are catalogued now; the upgrade seams are still
 * never called and must not be advertised.
 */
final class PluginLifecycleHookCatalogTest extends TestCase
{
    public function test_the_fired_plugin_lifecycle_hooks_are_catalogued(): void
    {
        $definitions = hook_definitions();

        foreach (['before_activate', 'after_activate', 'before_deactivate', 'after_deactivate', 'before_uninstall', 'after_uninstall'] as $event) {
            $this->assertArrayHasKey('cms.plugin.'.$event, $definitions, $event);
            $this->assertArrayHasKey('plugin', $definitions['cms.plugin.'.$event]->arguments, $event);
        }
    }

    public function test_lifecycle_hooks_core_never_fires_are_not_advertised(): void
    {
        $definitions = hook_definitions();

        foreach (['before_upgrade', 'after_upgrade'] as $event) {
            $this->assertArrayNotHasKey('cms.plugin.'.$event, $definitions, $event);
        }
    }
}
