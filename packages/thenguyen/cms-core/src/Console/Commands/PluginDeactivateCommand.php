<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Services\PluginLifecycleManager;

/**
 * Deactivate an active plugin by slug. Generic — works for any plugin.
 *
 * Disables the plugin only. Migrations are NEVER rolled back on deactivate, so a
 * plugin's data survives a disable/enable cycle. Refused (exit 1) while an
 * active plugin requires it.
 */
class PluginDeactivateCommand extends Command
{
    protected $signature = 'plugin:deactivate {slug : The plugin slug}';

    protected $description = 'Deactivate a TN CMS plugin by slug (does not roll back migrations).';

    public function handle(ExtensionManager $extension, PluginLifecycleManager $lifecycle): int
    {
        $slug = (string) $this->argument('slug');

        if (! $extension->isPluginActive($slug)) {
            $this->info("Plugin [{$slug}] is not active.");

            return self::SUCCESS;
        }

        $blockers = $lifecycle->deactivationBlockers($slug);

        // Trusted operator command.
        // Never report a deactivation the service refused or
        // could not audit (`cms:security:events --incomplete` lists the operation).
        if ($blockers !== [] || ! $lifecycle->deactivate($slug, LifecycleActor::system(SystemContext::console($this->getName() ?? 'plugin:deactivate')))) {
            $this->error($blockers !== []
                ? "Could not deactivate plugin [{$slug}]: it is required by the active plugin(s) ".implode(', ', $blockers).'. Deactivate them first.'
                : "Plugin [{$slug}] could not be deactivated, or its outcome could not be audited; check cms:security:events --incomplete.");

            return self::FAILURE;
        }

        $this->info("Plugin [{$slug}] deactivated. Clear caches if needed.");

        return self::SUCCESS;
    }
}
