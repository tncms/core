<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Contracts;

use TheNguyen\CMS\Support\Plugin;

/**
 * A plugin's own uninstall cleanup.
 *
 * Declared in plugin.json as `"uninstall": "Plugins\MyPlugin\Uninstaller"`
 * (a class under the plugin's own `Plugins\{StudlySlug}\` namespace with a
 * no-argument constructor). Core calls it while the plugin's files still
 * exist, after the plugin has been deactivated — its service providers are
 * NOT registered, so the handler must not rely on them.
 *
 * - `$purgeData = false`: the operator removes the code and KEEPS the data.
 *   Do only non-destructive cleanup (caches, scheduled work, temporary files).
 * - `$purgeData = true`: the operator explicitly asked to delete the plugin's
 *   data. Drop its own tables, settings, files. Core never deletes plugin-owned
 *   data itself.
 *
 * Failure semantics: throwing in purge mode ABORTS the uninstall and keeps the
 * plugin files, so the cleanup can be retried; throwing in keep-data mode is
 * reported as a warning and removal continues. The handler should therefore
 * be idempotent (a retry may run it again).
 */
interface PluginUninstaller
{
    public function uninstall(Plugin $plugin, bool $purgeData): void;
}
