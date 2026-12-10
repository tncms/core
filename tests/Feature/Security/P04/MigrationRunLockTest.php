<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;
use TheNguyen\CMS\Exceptions\ExtensionInstallBusyException;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * Operator migrate* commands and a plugin installation's migrations
 * share one node-local migration-run lock, so a pending plugin migration never runs in two processes.
 * Here another holder is simulated with
 * a second open handle on the same lock file (flock conflicts across handles).
 */
final class MigrationRunLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Console events are routed outside unit tests only; route them as a real artisan process does.
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
    }

    /** @return resource */
    private function holdElsewhere()
    {
        $handle = fopen(storage_path('app/tncms-installer-locks/migrations.lock'), 'c');
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'fixture: lock held by "another process"');

        return $handle;
    }

    public function test_migrate_is_not_started_while_another_migration_runs(): void
    {
        $handle = $this->holdElsewhere();

        try {
            Artisan::call('migrate', ['--force' => true]);
            $this->fail('migrate must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Another database maintenance operation', $e->getMessage());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'the refused command released the upgrade gate');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), 'runs once the lock is free');
    }

    public function test_a_plugin_migration_run_is_refused_while_another_migration_runs(): void
    {
        $handle = $this->holdElsewhere();

        try {
            $this->expectException(ExtensionInstallBusyException::class);
            ExtensionInstallTransaction::enterMigrationRun();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function test_the_lock_is_reentrant_and_released_in_this_process(): void
    {
        ExtensionInstallTransaction::enterMigrationRun();
        ExtensionInstallTransaction::enterMigrationRun();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), 'a nested migrate in the holder process runs');
        ExtensionInstallTransaction::leaveMigrationRun();
        ExtensionInstallTransaction::leaveMigrationRun();

        $handle = $this->holdElsewhere(); // released: another holder can take it
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** db:seed is a maintenance operation too. */
    public function test_db_seed_is_not_started_while_another_maintenance_operation_runs(): void
    {
        $handle = $this->holdElsewhere();

        try {
            Artisan::call('db:seed', ['--force' => true]);
            $this->fail('db:seed must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('db:seed was not started', $e->getMessage());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
    }

    /** A demo import is refused before any change while another maintenance operation runs. */
    public function test_a_demo_import_is_refused_before_any_change(): void
    {
        $theme = 'sec-p04r1-maint-lock';
        $dir = base_path('themes/'.$theme);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir.'/demo/d');
        \Illuminate\Support\Facades\File::put($dir.'/theme.json', (string) json_encode(['name' => $theme, 'slug' => $theme, 'version' => '1.0.0', 'author' => 't']));
        \Illuminate\Support\Facades\File::put($dir.'/demo/d/manifest.json', (string) json_encode(['type' => 'theme', 'owner' => $theme, 'slug' => 'd', 'name' => 'D', 'version' => '1.0.0', 'files' => ['theme_options' => 'theme-settings.json']]));
        \Illuminate\Support\Facades\File::put($dir.'/demo/d/theme-settings.json', (string) json_encode(['options' => [], 'settings' => ['general.site_tagline' => 'P04R1 refused']]));
        $handle = $this->holdElsewhere();

        try {
            $exit = Artisan::call('tncms:demo:import', ['owner' => $theme, 'slug' => 'd']);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        try {
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('Another database maintenance operation', Artisan::output());
            $this->assertNotSame('P04R1 refused', settings('general.site_tagline'));
            $this->assertNull(settings()->get('demo.imports.'.$theme.'.d'), 'no provenance written');
            $this->assertSame(0, Artisan::call('tncms:demo:import', ['owner' => $theme, 'slug' => 'd']), 'runs once the lock is free');
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    /** Nested legitimate maintenance in the holding process still runs (re-entrant). */
    public function test_a_seeder_inside_the_holding_process_runs(): void
    {
        ExtensionInstallTransaction::enterMigrationRun();

        try {
            $this->assertSame(0, Artisan::call('db:seed', ['--force' => true]));
        } finally {
            ExtensionInstallTransaction::leaveMigrationRun();
        }
    }

    /** An unusable lock refuses the demo import before any change and shows no raw text. */
    public function test_an_unusable_lock_refuses_a_demo_import_without_raw_text(): void
    {
        $theme = 'sec-p04r1-maint-lock2';
        $dir = base_path('themes/'.$theme);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir.'/demo/d');
        \Illuminate\Support\Facades\File::put($dir.'/theme.json', (string) json_encode(['name' => $theme, 'slug' => $theme, 'version' => '1.0.0', 'author' => 't']));
        \Illuminate\Support\Facades\File::put($dir.'/demo/d/manifest.json', (string) json_encode(['type' => 'theme', 'owner' => $theme, 'slug' => 'd', 'name' => 'D', 'version' => '1.0.0', 'files' => ['theme_options' => 'theme-settings.json']]));
        \Illuminate\Support\Facades\File::put($dir.'/demo/d/theme-settings.json', (string) json_encode(['options' => [], 'settings' => ['general.site_tagline' => 'P04R1 refused']]));
        $lock = storage_path('app/tncms-installer-locks/migrations.lock');
        $backup = $lock.'.p04r1';
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($lock));
        if (is_file($lock)) {
            rename($lock, $backup);
        }
        mkdir($lock); // fopen on a directory fails

        try {
            $exit = Artisan::call('tncms:demo:import', ['owner' => $theme, 'slug' => 'd']);
            $output = Artisan::output();
        } finally {
            rmdir($lock);
            if (is_file($backup)) {
                rename($backup, $lock);
            }
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('lock is unavailable (reference DI-', $output);
        $this->assertStringNotContainsString('could not be opened', $output);
        $this->assertNotSame('P04R1 refused', settings('general.site_tagline'));
    }
}
