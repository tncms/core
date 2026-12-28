<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Support\Plugin;

/**
 * List discovered plugins and whether each is active. Generic.
 */
class PluginListCommand extends Command
{
    protected $signature = 'plugin:list';

    protected $description = 'List discovered TN CMS plugins and their active state.';

    public function handle(ExtensionManager $extension): int
    {
        $plugins = $extension->plugins();
        // Fault Isolation TC2: every configured-active slug is listed with its derived state,
        // including Missing / Invalid / Activation required, so it can be reconciled
        // (`plugin:deactivate <slug>` works with the folder missing).
        $states = $extension->configuredActiveStates();
        $rows = array_map(static fn (Plugin $p): array => [
            $p->slug,
            $p->name,
            $p->version,
            isset($states[$p->slug]) ? 'yes' : 'no',
            $states[$p->slug] ?? 'inactive',
        ], $plugins);

        foreach ($states as $slug => $state) {
            if ($extension->findPlugin($slug) === null) {
                $rows[] = [$slug, '-', '-', 'yes', $state];
            }
        }

        if ($rows === []) {
            $this->info('No plugins discovered.');
        } else {
            $this->table(['Slug', 'Name', 'Version', 'Active', 'State'], $rows);
        }

        foreach ($states as $slug => $state) {
            if ($state !== ExtensionManager::STATE_ACTIVE) {
                $this->warn("Plugin [{$slug}] is configured active but does not run ({$state}). Run plugin:activate {$slug} after fixing it, or plugin:deactivate {$slug}.");
            }
        }

        // §6.2: a configuration cache built for another extension state is reported, never trusted silently.
        if (\TheNguyen\CMS\FaultIsolation\CacheFingerprint::configStale()) {
            $this->warn('The configuration cache is stale (built for another extension state). Run php artisan config:cache or config:clear.');
        }

        $theme = app('cms.theme')->committedState();
        if ($theme !== null && $theme !== 'active') {
            $this->warn('The configured theme ['.app('cms.theme')->activeSlug().'] does not run ('.$theme.'); a validated Core default (or the Core 503) is served.');
        }

        // Interrupted lifecycle operations (Recovery required).
        try {
            foreach (app(\TheNguyen\CMS\Security\LifecycleJournal::class)->incomplete() as $row) {
                $this->warn('Recovery required: '.$row['action'].' on ['.($row['target'] ?? '?').'] started '.$row['occurred_at'].' has no outcome.');
            }
        } catch (\Throwable) {
            $this->warn('The lifecycle journal could not be read.');
        }

        return self::SUCCESS;
    }
}
