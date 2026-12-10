<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\ChildPhp;
use Tests\TestCase;
use TheNguyen\CMS\Providers\CmsServiceProvider;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;
use TheNguyen\CMS\Upgrade\UpgradeId;
use TheNguyen\CMS\Upgrade\UpgradeLock;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeState;

/**
 * A database-mutating console command holds the Core-upgrade gate for its whole run,
 * whoever started it. An upgrade cannot begin while one runs, and none can run during an upgrade, except the
 * upgrade's own steps in the process that holds its execution lock.
 */
final class UpgradeCommandCoordinationTest extends TestCase
{
    private const PAUSED = 'Database migrations are paused';

    private ?Process $child = null;

    private function tmp(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-h3-cmd-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        File::deleteDirectory($this->tmp());
        File::ensureDirectoryExists($this->tmp());
        $this->assertFalse((new UpgradeLock(storage_path('app/upgrades')))->isLocked(), 'no real upgrade reservation may exist before this test');
    }

    protected function tearDown(): void
    {
        if ($this->child !== null && $this->child->isRunning()) {
            $this->child->stop(0);
        }
        File::deleteDirectory($this->tmp());
        parent::tearDown();
    }

    /** Route console events in this test process, as a real artisan process does. */
    private function routeConsoleEvents(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
    }

    /** @return array<string,string> env for a real artisan child process (console events are routed outside unit tests) */
    private function env(array $extra = []): array
    {
        return ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'APP_ENV' => 'local', ...$extra];
    }

    private function waitReady(): void
    {
        for ($i = 0; $i < 600 && ! is_file($this->tmp().'/sync.ready'); $i++) {
            if (! $this->child->isRunning()) {
                $this->fail('the child ended before the sync point: '.$this->child->getOutput().$this->child->getErrorOutput());
            }
            usleep(100000);
        }
        $this->assertFileExists($this->tmp().'/sync.ready', 'precondition: the child reached the sync point');
    }

    private function startBlockingSeed(): void
    {
        $this->child = new Process([...ChildPhp::command(), base_path('artisan'), 'db:seed', '--class=Tests\\Support\\H3BlockingSeeder', '--force', '--no-interaction'],
            base_path(), $this->env(['H3_SYNC' => $this->tmp().'/sync']), null, 180);
        $this->child->start();
        $this->waitReady();
    }

    public function test_every_coordinated_command_is_refused_during_an_upgrade_however_it_was_started(): void
    {
        $upgrade = app('cms.upgrade');
        $this->assertTrue($upgrade->lock()->acquire('h3-upgrade'));

        try {
            foreach (CmsServiceProvider::UPGRADE_COORDINATED_COMMANDS as $command) {
                try {
                    CmsServiceProvider::enterCommandCoordination($command);
                    $this->fail("{$command} must be refused");
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString(self::PAUSED, $e->getMessage());
                } finally {
                    CmsServiceProvider::leaveCommandCoordination($command); // what CommandFinished does after a refusal
                }
            }
            CmsServiceProvider::enterCommandCoordination('migrate:status'); // read-only: never coordinated
            CmsServiceProvider::leaveCommandCoordination('migrate:status');
        } finally {
            $upgrade->lock()->release('h3-upgrade');
        }

        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'refused starts hold nothing');
    }

    public function test_a_programmatic_call_without_authority_is_refused_and_one_with_it_reuses_it(): void
    {
        $this->routeConsoleEvents();
        $upgrade = app('cms.upgrade');
        $this->assertTrue($upgrade->lock()->acquire('h3-upgrade'));

        try {
            try {
                Artisan::call('migrate', ['--pretend' => true, '--force' => true]);
                $this->fail('an Artisan::call without upgrade authority must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString(self::PAUSED, $e->getMessage());
            }

            // The upgrade's own step: this process holds the execution lock, so its nested migrate runs.
            $this->assertTrue($upgrade->lock()->holdExecution());
            try {
                $this->assertSame(0, Artisan::call('migrate', ['--pretend' => true, '--force' => true]));
                $this->assertSame(0, Artisan::call('migrate', ['--pretend' => true, '--force' => true]), 'repeatable: no self-deadlock');
            } finally {
                $upgrade->lock()->releaseExecution();
            }
            $this->assertFalse($upgrade->lock()->executionHeldHere(), 'depth restored');
        } finally {
            $upgrade->lock()->release('h3-upgrade');
        }
    }

    public function test_the_gate_is_held_for_the_whole_command_and_released_after_success_and_after_an_exception(): void
    {
        $this->routeConsoleEvents();
        $observed = null;
        $this->app['events']->listen(\Illuminate\Console\Events\CommandStarting::class, function () use (&$observed): void {
            $observed = ExtensionInstallTransaction::lifecycleIsQuiet(); // listeners run after the coordination one
        });

        $this->assertSame(0, Artisan::call('migrate', ['--pretend' => true, '--force' => true]));
        $this->assertFalse($observed, 'while the command runs, an upgrade cannot pass its quiet check');
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'released after success');

        try {
            Artisan::call('db:seed', ['--class' => 'Tests\\Support\\H3NoSuchSeeder', '--force' => true]);
        } catch (\Throwable) {
            // the command failed; what matters is the gate afterwards
        }
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'released after an exception');

        // Nested inside a held lifecycle gate (an extension operation running migrations) it reuses the hold.
        ExtensionInstallTransaction::enterForCommand();
        try {
            $this->assertSame(0, Artisan::call('migrate', ['--pretend' => true, '--force' => true]));
            $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet(), 'the outer hold is not released early');
        } finally {
            ExtensionInstallTransaction::leaveForCommand();
        }
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
    }

    /** Review follow-up: a finish whose start never reached the listener must not release an outer command's hold. */
    public function test_an_unpaired_finish_never_releases_an_outer_hold(): void
    {
        CmsServiceProvider::enterCommandCoordination('migrate');
        try {
            CmsServiceProvider::leaveCommandCoordination('db:seed'); // its start was skipped by an earlier listener
            $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet(), 'the outer migrate still holds the gate');
        } finally {
            CmsServiceProvider::leaveCommandCoordination('migrate');
        }
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'its own finish releases it');
        CmsServiceProvider::leaveCommandCoordination('migrate'); // a stray finish is a no-op
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());

        // Same name: an inner migrate whose start was skipped must not release the outer migrate's hold.
        [$outer, $inner] = [new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Input\ArrayInput([])];
        CmsServiceProvider::enterCommandCoordination('migrate', $outer);
        try {
            CmsServiceProvider::leaveCommandCoordination('migrate', $inner);
            $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet(), 'the outer same-name run still holds the gate');
        } finally {
            CmsServiceProvider::leaveCommandCoordination('migrate', $outer);
        }
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
    }

    /**
     * Review follow-up: a web request (not running in console) that calls Artisan::call('migrate') during an
     * upgrade is refused too. The web installer and updater run migrations that way.
     */
    public function test_a_web_process_artisan_call_is_coordinated_too(): void
    {
        $script = $this->tmp().'/web.php';
        file_put_contents($script, '<?php
            require $argv[1]."/vendor/autoload.php";
            $app = require $argv[1]."/bootstrap/app.php";
            $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
            echo $app->runningInConsole() ? "console
" : "web
";
            try {
                echo "rc=", Illuminate\Support\Facades\Artisan::call("migrate", ["--pretend" => true, "--force" => true]), "
";
            } catch (Throwable $e) {
                echo "refused: ", $e->getMessage(), "
";
            }');
        $upgrade = app('cms.upgrade');
        $this->assertTrue($upgrade->lock()->acquire('h3-upgrade'));
        try {
            $child = new Process([...ChildPhp::command(), $script, base_path()], base_path(), $this->env(['APP_RUNNING_IN_CONSOLE' => 'false']), null, 120);
            $child->run();
        } finally {
            $upgrade->lock()->release('h3-upgrade');
        }

        $out = $child->getOutput();
        $this->assertStringStartsWith("web
", $out, 'precondition: the child is not a console process: '.$out.$child->getErrorOutput());
        $this->assertStringContainsString('refused: A Core upgrade is in progress', $out, $out.$child->getErrorOutput());
    }

    /** CLI first: a real `artisan db:seed` mid-run blocks an upgrade from starting; when it ends, it may start. */
    public function test_a_running_artisan_command_blocks_an_upgrade_until_it_finishes(): void
    {
        $this->startBlockingSeed();

        $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet());
        $root = $this->tmp().'/site';
        $mgr = new UpgradeManager($root, null, null, static fn () => throw new \RuntimeException('no db'));
        $id = UpgradeId::generate();
        $mgr->store()->create($id, ['status' => UpgradeState::PREFLIGHT_PASSED]);
        $r = $mgr->runBackup($id);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('a database command is running', $r['reason']);
        $this->assertFalse($mgr->lock()->isLocked(), 'the refused upgrade left no reservation');

        touch($this->tmp().'/sync.go');
        $this->child->wait();
        $this->assertSame(0, $this->child->getExitCode(), $this->child->getErrorOutput());
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'released when the command ends');
    }

    public function test_a_killed_artisan_command_releases_the_gate(): void
    {
        $this->startBlockingSeed();
        $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet());

        $this->child->stop(0);
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'the OS released the killed process\'s hold');
    }

    /** Upgrade first, in independent processes: an operator command and a programmatic call are both refused. */
    public function test_during_an_upgrade_real_commands_and_programmatic_calls_are_refused(): void
    {
        $lock = new UpgradeLock(storage_path('app/upgrades'));
        $this->assertTrue($lock->acquire('h3-real'));
        $script = $this->tmp().'/call.php';
        file_put_contents($script, '<?php require $argv[1]."/vendor/autoload.php"; $app = require $argv[1]."/bootstrap/app.php";'
            .' $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
            .' if (($argv[2] ?? "") === "with-authority") { app("cms.upgrade")->lock()->holdExecution() || exit(6); }'
            .' try { $c = Illuminate\Support\Facades\Artisan::call("migrate", ["--pretend" => true, "--force" => true]); echo "ran:$c"; exit(0); }'
            .' catch (Throwable $e) { echo "refused:".$e->getMessage(); exit(4); }');

        try {
            $seed = new Process([...ChildPhp::command(), base_path('artisan'), 'db:seed', '--class=Tests\\Support\\H3BlockingSeeder', '--force', '--no-interaction'], base_path(), $this->env(), null, 120);
            $seed->run();
            $call = new Process([...ChildPhp::command(), $script, base_path()], base_path(), $this->env(), null, 120);
            $call->run();
            $own = new Process([...ChildPhp::command(), $script, base_path(), 'with-authority'], base_path(), $this->env(), null, 120);
            $own->run();
        } finally {
            $lock->release('h3-real');
        }

        $this->assertNotSame(0, $seed->getExitCode());
        $this->assertStringContainsString(self::PAUSED, $seed->getOutput().$seed->getErrorOutput());
        $this->assertSame(4, $call->getExitCode(), $call->getOutput().$call->getErrorOutput());
        $this->assertStringContainsString(self::PAUSED, $call->getOutput());
        $this->assertSame(0, $own->getExitCode(), 'the process holding the upgrade execution lock runs its own step: '.$own->getOutput().$own->getErrorOutput());
        $this->assertStringContainsString('ran:0', $own->getOutput());
    }
}
