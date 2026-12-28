<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Support\Facades\File;
use TheNguyen\CMS\FaultIsolation\CacheFingerprint;

/**
 * RA-6 / CLI cache reconciliation (AR-2 §3): a parameterless, fixed Core list. Route cache
 * and its fingerprint record, config cache and its fingerprint, event cache, compiled views,
 * Filament component/icon caches, settings cache entry. No artisan command, no caller path.
 * Deleting files runs no code; the next normal boot rebuilds from the eligible set.
 */
final class CacheReconciler
{
    /** @return list<string> what was removed (relative names only) */
    public function run(): array
    {
        $app = app();
        $removed = [];
        $files = [
            $app->getCachedRoutesPath(),
            CacheFingerprint::fileFor($app->getCachedRoutesPath()),
            $app->getCachedConfigPath(),
            CacheFingerprint::fileFor($app->getCachedConfigPath()),
            $app->getCachedEventsPath(),
        ];

        foreach ($files as $file) {
            if (is_file($file) && @unlink($file)) {
                $removed[] = basename($file);
            }
        }

        foreach ([(string) config('view.compiled', storage_path('framework/views')), $app->bootstrapPath('cache/filament')] as $dir) {
            if ($dir !== '' && File::isDirectory($dir)) {
                foreach (File::files($dir) as $file) {
                    if (str_ends_with($file->getFilename(), '.php')) {
                        @unlink($file->getPathname());
                    }
                }
                foreach (File::directories($dir) as $sub) {
                    File::deleteDirectory($sub);
                }
                $removed[] = basename($dir);
            }
        }

        settings()->clearCache();
        $removed[] = 'settings';

        return $removed;
    }
}
