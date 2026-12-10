<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Media;

use Illuminate\Support\Facades\File;
use TheNguyen\CMS\Support\CmsPath;

/**
 * Execution-denial guard for the public uploads tree.
 *
 * The Core source of the guard is resources/uploads-guard/uploads.htaccess; it is
 * installed as <CmsPath::uploads()>/.htaccess when missing. An existing file that
 * differs is treated as operator-owned and kept unless $force is set.
 *
 * Called only on write/lifecycle paths (installer, upgrade finalisation, creation
 * of the uploads directory, media writes, `cms:uploads:guard`), never per request.
 * Apache/LiteSpeed only: Nginx needs the server rule documented in CMS_GUIDE.md.
 */
final class UploadsGuard
{
    public const INSTALLED = 'installed';

    public const PRESENT = 'present';

    public const CUSTOMISED = 'customised';

    public const FILENAME = '.htaccess';

    public static function source(): string
    {
        return dirname(__DIR__, 2).'/resources/uploads-guard/uploads.htaccess';
    }

    public function path(): string
    {
        return CmsPath::uploads().DIRECTORY_SEPARATOR.self::FILENAME;
    }

    /** @return self::INSTALLED|self::PRESENT|self::CUSTOMISED */
    public function ensure(bool $force = false): string
    {
        $target = $this->path();
        $expected = (string) File::get(self::source());

        if (is_file($target)) {
            if (File::get($target) === $expected) {
                return self::PRESENT;
            }

            if (! $force) {
                return self::CUSTOMISED;
            }
        }

        File::ensureDirectoryExists(dirname($target), 0755);
        File::put($target, $expected, true);

        return self::INSTALLED;
    }

    /** Best-effort variant for lifecycle hooks: never throws, reports failures. */
    public function ensureQuietly(): void
    {
        try {
            $this->ensure();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
