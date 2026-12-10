<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

/**
 * The outcome of PluginLifecycleManager::uninstall().
 *
 * - success: the plugin directory was removed (removed = true).
 * - purgedData: the plugin's uninstaller ran successfully in purge mode — true
 *   even when the later directory removal failed, so the operator knows the
 *   data is already gone.
 * - warnings: non-fatal notes (keep-data cleanup failure, inactive dependants).
 */
final readonly class PluginUninstallResult
{
    /** @param  list<string>  $warnings */
    public function __construct(
        public bool $success,
        public string $slug,
        public string $message,
        public bool $removed = false,
        public bool $purgedData = false,
        public array $warnings = [],
    ) {}

    public static function refused(string $slug, string $message): self
    {
        return new self(false, $slug, $message);
    }

    public function toInstallResult(): InstallResult
    {
        return $this->success
            ? InstallResult::ok('plugin', $this->slug, '', $this->message, $this->warnings)
            : InstallResult::failure('plugin', $this->message, [], $this->slug);
    }
}
