<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Seeder;

/**
 * Test fixture: a db:seed run that stops at a known point. It writes "<H3_SYNC>.ready" and waits
 * (bounded) for "<H3_SYNC>.go", so a test can act while a real `artisan db:seed` process is mid-run.
 */
final class H3BlockingSeeder extends Seeder
{
    public function run(): void
    {
        $sync = (string) getenv('H3_SYNC');
        if ($sync === '') {
            return;
        }
        file_put_contents($sync.'.ready', (string) getmypid());
        for ($i = 0; $i < 1200 && ! is_file($sync.'.go'); $i++) {
            usleep(100000);
        }
    }
}
