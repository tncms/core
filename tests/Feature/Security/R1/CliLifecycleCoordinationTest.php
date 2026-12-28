<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use App\Filament\Admin\Pages\InstalledPluginsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\ChildPhp;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Providers\CmsServiceProvider;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;
use TheNguyen\CMS\Upgrade\UpgradeManager;

/**
 * The Artisan lifecycle commands share the HTTP coordination boundary. A holder in an
 * independent process (another CLI or web request) and a Core upgrade both refuse them with exit 1, a
 * BUSY journal row and no state change; an operator-launched `migrate*` is refused during an upgrade.
 */
final class CliLifecycleCoordinationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-h2-cli-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root().'/plugins']);
        File::ensureDirectoryExists($this->root().'/plugins/ca');
        File::put($this->root().'/plugins/ca/plugin.json', (string) json_encode(['name' => 'H2 ca', 'slug' => 'ca', 'version' => '1.0.0', 'author' => 'H2']));
        $this->app->instance('cms.upgrade', new UpgradeManager($this->root().'/site'));
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function active(): bool
    {
        $list = (array) json_decode((string) DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->value('value'), true);

        return in_array('ca', $list, true);
    }

    private function busyRows(string $action): int
    {
        return DB::table('cms_security_events')->where('action', $action)->get()
            ->filter(static fn ($r): bool => (json_decode((string) $r->after_state, true)['stage'] ?? null) === 'busy')->count();
    }

    /** Run $check while an independent PHP process holds the plugin's lifecycle lock. */
    private function whileHeldElsewhere(\Closure $check): void
    {
        $lock = ExtensionInstallTransaction::lockPathFor($this->root().'/plugins', 'ca');
        $ready = $this->root().'/ready';
        $holder = new Process([...ChildPhp::command(), '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); touch($argv[2]); sleep(30);', $lock, $ready]);
        $holder->start();

        try {
            for ($i = 0; $i < 150 && ! is_file($ready); $i++) {
                usleep(100_000);
            }
            $this->assertFileExists($ready, 'the independent process holds the lock');
            $check();
        } finally {
            $holder->stop(0);
        }
    }

    public function test_cli_activation_is_refused_while_another_process_holds_the_plugin(): void
    {
        $this->whileHeldElsewhere(function (): void {
            $this->assertSame(1, Artisan::call('plugin:activate', ['slug' => 'ca']));
            $this->assertStringContainsString('in progress', Artisan::output());
            $this->assertFalse($this->active());
        });

        $this->assertSame(1, $this->busyRows('plugin.activate'));
        $this->assertSame(0, Artisan::call('plugin:activate', ['slug' => 'ca']), 'lock released with the holder');
        $this->assertTrue($this->active());
    }

    public function test_cli_deactivation_is_refused_while_another_process_holds_the_plugin(): void
    {
        $this->assertSame(0, Artisan::call('plugin:activate', ['slug' => 'ca']));

        $this->whileHeldElsewhere(function (): void {
            $this->assertSame(1, Artisan::call('plugin:deactivate', ['slug' => 'ca']));
            $this->assertTrue($this->active());
        });

        $this->assertSame(1, $this->busyRows('plugin.deactivate'));
        $this->assertSame(0, Artisan::call('plugin:deactivate', ['slug' => 'ca']));
        $this->assertFalse($this->active());
    }

    public function test_cli_lifecycle_is_refused_during_a_core_upgrade(): void
    {
        $this->assertTrue(app('cms.upgrade')->lock()->acquire('h2-upgrade'));

        $this->assertSame(1, Artisan::call('plugin:activate', ['slug' => 'ca']));
        $this->assertStringContainsString('Core upgrade is in progress', Artisan::output());
        $this->assertFalse($this->active());

        app('cms.upgrade')->lock()->release('h2-upgrade');
        $this->assertSame(0, Artisan::call('plugin:activate', ['slug' => 'ca']));
        $this->assertTrue($this->active());
    }

    public function test_a_web_activation_is_refused_while_a_cli_operation_holds_the_plugin(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $this->whileHeldElsewhere(function (): void {
            Livewire::test(InstalledPluginsPage::class)->call('activate', 'ca');
            $this->assertFalse($this->active());
        });

        $this->assertSame(1, $this->busyRows('plugin.activate'));
        Livewire::test(InstalledPluginsPage::class)->call('activate', 'ca');
        $this->assertTrue($this->active());
    }

    // The argv-only check was replaced by a gate held for the whole command, for operator and
    // programmatic calls alike; see UpgradeCommandCoordinationTest.

    /** End to end: a real `php artisan migrate` process, launched by an operator, during an upgrade. */
    public function test_a_real_artisan_migrate_process_is_refused_during_an_upgrade(): void
    {
        $lock = new \TheNguyen\CMS\Upgrade\UpgradeLock(storage_path('app/upgrades'));
        $this->assertFalse($lock->isLocked(), 'no real upgrade lock may exist before this test');
        $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'APP_ENV' => 'local']; // Laravel routes console events only outside unit tests
        $env['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32)); // the child's boot must not depend on the developer's .env
        $this->assertTrue($lock->acquire('h2-real'));

        $runs = [];
        try {
            // Options before the command name must not hide it (review finding on the first guard).
            foreach ([['migrate', '--pretend', '--no-interaction'], ['--no-interaction', 'migrate', '--pretend'], ['--env=local', 'migrate', '--pretend']] as $args) {
                $process = new Process([...ChildPhp::command(), base_path('artisan'), ...$args], base_path(), $env, null, 120);
                $process->run();
                $runs[implode(' ', $args)] = $process;
            }
        } finally {
            $lock->release('h2-real');
        }

        foreach ($runs as $label => $refused) {
            $this->assertNotSame(0, $refused->getExitCode(), $label);
            $this->assertStringContainsString('Database migrations are paused', $refused->getOutput().$refused->getErrorOutput(), $label);
        }

        $allowed = new Process([...ChildPhp::command(), base_path('artisan'), 'migrate', '--pretend', '--no-interaction'], base_path(), $env, null, 120);
        $allowed->run();
        $this->assertStringNotContainsString('Database migrations are paused', $allowed->getOutput().$allowed->getErrorOutput());
    }
}
