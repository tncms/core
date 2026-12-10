<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Services\PluginLifecycleManager;

/**
 * Uninstall an inactive plugin through the plugin uninstall lifecycle.
 * Same service as the admin Delete
 * action: dependency protection, `cms.plugin.before_uninstall`, the plugin's
 * own uninstaller, removal of its files, `cms.plugin.after_uninstall`.
 *
 * Data is KEPT unless --purge-data is given; purging asks the plugin's own
 * uninstaller to delete its data (Core never deletes plugin data itself).
 * Also the way to remove a plugin folder whose manifest is broken.
 */
class PluginUninstallCommand extends Command
{
    protected $signature = 'plugin:uninstall
        {slug : The plugin slug (its folder name)}
        {--purge-data : Ask the plugin to delete its own data as well}';

    protected $description = 'Uninstall an inactive TN CMS plugin (keeps its data unless --purge-data).';

    public function handle(PluginLifecycleManager $lifecycle): int
    {
        $slug = (string) $this->argument('slug');
        // A trusted operator command; the
        // uninstall is authorized, locked and journaled as `plugin.delete`.
        $result = $lifecycle->uninstall($slug, (bool) $this->option('purge-data'), LifecycleActor::system(SystemContext::console($this->getName() ?? 'plugin:uninstall')));

        foreach ($result->warnings as $warning) {
            $this->warn($warning);
        }

        if (! $result->success) {
            $this->error("Could not uninstall plugin [{$slug}]: {$result->message}");

            return self::FAILURE;
        }

        $this->info($result->message);

        return self::SUCCESS;
    }
}
