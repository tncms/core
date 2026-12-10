<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Media\UploadsGuard;

/**
 * Install the public uploads execution guard. Run once
 * after upgrading from a release that did not ship it; safe to re-run.
 */
final class UploadsGuardCommand extends Command
{
    protected $signature = 'cms:uploads:guard {--force : Replace a customised guard with the Core version}';

    protected $description = 'Install the execution-denial guard in the public uploads directory (Apache/LiteSpeed).';

    public function handle(UploadsGuard $guard): int
    {
        $status = $guard->ensure((bool) $this->option('force'));

        match ($status) {
            UploadsGuard::INSTALLED => $this->info('Uploads guard installed: '.$guard->path()),
            UploadsGuard::PRESENT => $this->info('Uploads guard already present and current.'),
            UploadsGuard::CUSTOMISED => $this->warn('Uploads guard exists but is customised; kept. Use --force to replace it with the Core version.'),
        };

        $this->line('Nginx ignores .htaccess: add the /uploads/ rule from CMS_GUIDE.md to your server block.');

        return self::SUCCESS;
    }
}
