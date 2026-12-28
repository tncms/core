<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Fault Isolation §5.3 (C8, fail-closed): the verified backfill of activation records.
 *
 * A committed-active plugin gets a record only if it is discovered, valid, its database
 * verifies, its requirements are met and its providers resolve; the committed theme (or
 * `default` when none is set) only if its manifest, required views and asset manifest
 * validate at file level. Everything else stays "Activation required" and is listed by
 * `plugin:list` and the admin. No extension code runs; nothing is activated, deactivated
 * or purged. Existing records are kept, so the migration is idempotent.
 */

// RF-1 (P09-NEW-005): this file also runs inside the previous release's updater process. Where that
// site's Composer autoloader is an authoritative classmap, a class the old map does not list cannot be
// autoloaded, so the two classes new in this release are made available here: the registered autoloaders
// first (any new process, a non-authoritative old one), else their canonical files beside this package.
// Never declares a class twice; fails loudly (the updater then rolls back) when a class cannot be loaded.
(static function (): void {
    $dir = realpath(dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'FaultIsolation');

    foreach (['ActivationRecord', 'ActivationRecordBackfill'] as $name) {
        $class = 'TheNguyen\\CMS\\FaultIsolation\\'.$name;

        if (class_exists($class)) {
            continue;
        }

        $file = $dir === false ? false : realpath($dir.DIRECTORY_SEPARATOR.$name.'.php');

        if ($file === false || ! is_file($file) || ! str_starts_with($file, $dir.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("The upgrade cannot load {$class}: its file is missing from the Core package.");
        }

        require_once $file;

        if (! class_exists($class, false)) {
            throw new RuntimeException("The upgrade cannot load {$class}: {$name}.php does not declare it.");
        }
    }
})();

return new class extends Migration
{
    public function up(): void
    {
        // Self-contained backfill: this migration also runs inside the previous release's packaged
        // updater, whose ExtensionManager/ThemeManager were loaded before the new files were promoted
        // (P09-NEW-001). Never call methods those classes gained in this release from here.
        $backfill = new ActivationRecordBackfill;

        if (! $backfill->schemaReady()) {
            return;
        }

        $context = SystemContext::migration('backfill_extension_activation_records');

        $plugins = $backfill->plugins($context);
        $theme = $backfill->theme($context);

        $refused = array_filter($plugins, static fn (string $outcome): bool => ! in_array($outcome, ['recorded', 'kept'], true));

        if ($refused !== [] || $theme === 'not_validated') {
            Log::warning('TN CMS: some active extensions need activation after this upgrade (Activation required).', [
                'plugins' => $refused,
                'theme' => $theme,
            ]);
        }
    }

    public function down(): void
    {
        // Records are never removed by a rollback: without them nothing would run.
    }
};
