<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\ChildPhp;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Upgrade\UpgradeId;
use TheNguyen\CMS\Upgrade\UpgradeLock;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeState;

/**
 * An upgrade step running in ANOTHER process keeps its authority for as long
 * as that process lives, however old the reservation record looks. Each test runs the step in a real child
 * process that stops at a known point (a sync file), so the outcome does not depend on timing.
 */
final class UpgradeExecutionAuthorityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private ?Process $child = null;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-h3-exec-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        File::ensureDirectoryExists($this->root().'/site/tools/distribution');
        File::ensureDirectoryExists($this->root().'/site/app');
        File::put($this->root().'/site/app/Core.php', "<?php // core
");
        File::put($this->root().'/site/tools/distribution/manifest.php', "<?php return ['core_ownership' => ['replace_dirs' => ['app'], 'replace_files' => [],"
            ." 'preserve_prefixes' => ['.env', 'storage/'], 'preserve_siblings' => [], 'regenerate_commands' => []]];
");
        config(['cms.paths.plugins' => $this->root().'/plugins']);
        File::ensureDirectoryExists($this->root().'/plugins/la');
        File::put($this->root().'/plugins/la/plugin.json', (string) json_encode(['name' => 'H3 la', 'slug' => 'la', 'version' => '1.0.0', 'author' => 'H3']));
        $this->app->instance('cms.upgrade', new UpgradeManager($this->root().'/site', null, null, static fn () => throw new \RuntimeException('no db')));
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        if ($this->child !== null && $this->child->isRunning()) {
            $this->child->stop(0);
        }
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function upgrade(): UpgradeManager
    {
        return app('cms.upgrade');
    }

    private function activate(): bool
    {
        return app('cms.plugin_lifecycle')->activate('la', LifecycleActor::system(SystemContext::console('h3-exec')))->success;
    }

    private function attempt(string $status): string
    {
        $id = UpgradeId::generate();
        $this->upgrade()->store()->create($id, ['status' => $status]);

        return $id;
    }

    /**
     * Start runBackup($id) in a child process (no Laravel app, like the CLI bridge) that stops inside the
     * backup, after the reservation is taken, until the "go" file exists.
     */
    private function startBackupChild(string $id): void
    {
        $script = $this->root().'/child-backup.php';
        file_put_contents($script, <<<'PHP'
<?php
require $argv[1];
[$root, $id, $sync] = [$argv[2], $argv[3], $argv[4]];
Illuminate\Container\Container::setInstance(new Illuminate\Foundation\Application($root)); // storage_path() like the booted CLI bridge
$m = new class($root, $sync) extends TheNguyen\CMS\Upgrade\UpgradeManager {
    public function __construct(string $root, private string $sync) { parent::__construct($root, null, null, static fn () => throw new RuntimeException('no db')); }
    public function backupDatabase(string $backupDir): array {
        file_put_contents($this->sync.'.ready', (string) getmypid());
        for ($i = 0; $i < 1200 && ! is_file($this->sync.'.go'); $i++) { usleep(100000); }
        if (! is_file($this->sync.'.go')) { exit(5); }
        return parent::backupDatabase($backupDir);
    }
    protected function enterMaintenance(): void {}
    protected function exitMaintenance(): void {}
    protected function databaseIsDumpable(): bool { return false; }
};
$r = $m->runBackup($id);
fwrite(STDOUT, json_encode($r));
exit($r['ok'] ? 0 : 1);
PHP);
        $this->child = new Process([...ChildPhp::command(), $script, base_path('vendor/autoload.php'), $this->root().'/site', $id, $this->root().'/sync']);
        $this->child->setTimeout(180);
        $this->child->start();
        for ($i = 0; $i < 300 && ! is_file($this->root().'/sync.ready'); $i++) {
            if (! $this->child->isRunning()) {
                $this->fail('the child ended before the sync point: '.$this->child->getOutput().$this->child->getErrorOutput());
            }
            usleep(100000);
        }
        $this->assertFileExists($this->root().'/sync.ready', 'precondition: the child reached the sync point');
    }

    /** Make the reservation look as if its owner last showed progress $seconds ago. */
    private function age(int $seconds): void
    {
        $file = $this->upgrade()->lock()->path();
        $owner = (array) json_decode((string) file_get_contents($file), true);
        $owner['acquired_at'] = gmdate('c', time() - $seconds);
        if (isset($owner['heartbeat_at'])) {
            $owner['heartbeat_at'] = gmdate('c', time() - $seconds);
        }
        file_put_contents($file, (string) json_encode($owner));
    }

    /** SIGSTOP/SIGCONT on Linux (numeric: the pcntl constants may be absent); null where a process cannot be suspended. */
    private function signals(): ?array
    {
        return \PHP_OS_FAMILY === 'Linux' ? [19, 18] : null;
    }

    public function test_a_live_executor_past_the_ttl_is_never_taken_over_by_any_entry_point(): void
    {
        $a = $this->attempt(UpgradeState::PREFLIGHT_PASSED);
        $b = $this->attempt(UpgradeState::PREFLIGHT_PASSED);
        $this->startBackupChild($a);
        if (($signals = $this->signals()) !== null) {
            $this->child->signal($signals[0]); // a really suspended process
            for ($i = 0, $state = ''; $i < 50 && $state !== 'T'; $i++, usleep(20000)) {
                $state = preg_match('/\) (\w) /', (string) @file_get_contents('/proc/'.$this->child->getPid().'/stat'), $m) === 1 ? $m[1] : '';
            }
            $this->assertSame('T', $state, 'precondition: the child is stopped');
        }
        $this->assertTrue($this->upgrade()->lock()->isOwnedBy($a), 'precondition: A holds the reservation');
        $this->age(UpgradeLock::STALE_AFTER + 600);
        $record = (string) file_get_contents($this->upgrade()->lock()->path());
        $backupDir = $this->upgrade()->backupDir($a);

        $this->assertFalse($this->upgrade()->lock()->isStale(), 'an old record is not stale while its executor lives');
        $this->assertFalse($this->upgrade()->lock()->acquire('h3-intruder'), 'no second upgrade takes over');
        $this->assertFalse($this->upgrade()->runBackup($b)['ok'], 'a second backup is refused');
        $this->assertFalse($this->upgrade()->discard($a)['ok'], 'discard refused while A executes');
        $this->assertFalse($this->upgrade()->purgeAttempt($a)['ok'], 'purge refused while A executes');
        $this->assertFalse($this->upgrade()->manualRecover($a)['ok'], 'recovery refused while A executes');
        $this->assertTrue($this->upgrade()->retryCleanup($a)['refused'] ?? false, 'cleanup refused while A executes');
        $this->assertFalse($this->activate(), 'extension lifecycle stays paused');
        $this->assertSame($record, (string) file_get_contents($this->upgrade()->lock()->path()), 'the reservation was never replaced');
        $this->assertSame(UpgradeState::BACKUP_STARTED, $this->upgrade()->store()->load($a)['status']);
        $this->assertSame(UpgradeState::PREFLIGHT_PASSED, $this->upgrade()->store()->load($b)['status']);

        if ($signals !== null) {
            $this->child->signal($signals[1]);
        }
        touch($this->root().'/sync.go');
        $this->child->wait();
        $this->assertSame(0, $this->child->getExitCode(), $this->child->getOutput().$this->child->getErrorOutput());
        $this->assertSame(UpgradeState::BACKUP_VERIFIED, $this->upgrade()->store()->load($a)['status'], 'A finished its own step');
        $this->assertTrue($this->upgrade()->lock()->isOwnedBy($a), 'A keeps its reservation for the apply');
        $this->assertDirectoryExists($backupDir, 'A\'s backup was not removed under it');
        $this->assertTrue($this->upgrade()->lock()->executionHeldHere() === false && ! $this->upgrade()->lock()->executionHeldElsewhere(), 'execution authority released at exit');
    }

    public function test_after_the_executor_dies_its_record_fails_closed_until_the_ttl_then_is_recoverable(): void
    {
        $a = $this->attempt(UpgradeState::PREFLIGHT_PASSED);
        $this->startBackupChild($a);
        $this->child->stop(0); // terminated while holding authority
        $this->assertFalse($this->child->isRunning());

        $this->assertFalse($this->upgrade()->lock()->executionHeldElsewhere(), 'the OS released the dead process\'s lock');
        $this->assertTrue($this->upgrade()->lock()->isOwnedBy($a), 'the reservation record stays');
        $this->assertFalse($this->upgrade()->lock()->isStale(), 'within the TTL it is still fail-closed');
        $this->assertFalse($this->upgrade()->lock()->acquire('h3-next'));
        $this->assertFalse($this->activate());

        $this->age(UpgradeLock::STALE_AFTER + 60);
        $this->assertTrue($this->upgrade()->lock()->isStale(), 'dead and expired: now reclaimable');
        $this->assertTrue($this->upgrade()->discard($a)['ok'], 'the operator resolves the dead attempt');
        $this->assertFalse($this->upgrade()->lock()->isLocked());
        $this->assertTrue($this->activate(), 'lifecycle resumes once resolved');
    }

    public function test_a_stale_attempt_is_never_resumed_after_another_upgrade_took_over(): void
    {
        $a = $this->attempt(UpgradeState::BACKUP_VERIFIED);
        $this->assertTrue($this->upgrade()->lock()->acquire($a));
        $this->age(UpgradeLock::STALE_AFTER + 60); // A died long ago
        $this->assertTrue($this->upgrade()->lock()->acquire('h3-recoverer'), 'reclaimed after death + TTL');

        $resume = $this->upgrade()->apply($a);
        $this->assertFalse($resume['ok'], 'A cannot resume over the new owner');
        $this->assertTrue($this->upgrade()->lock()->isOwnedBy('h3-recoverer'));
        $this->assertSame(UpgradeState::BACKUP_VERIFIED, $this->upgrade()->store()->load($a)['status'], 'A changed nothing');
    }

    public function test_an_attempt_prepared_for_another_core_version_is_never_applied(): void
    {
        $a = UpgradeId::generate();
        $this->upgrade()->store()->create($a, ['status' => UpgradeState::BACKUP_VERIFIED, 'source_version' => '0.0.0-not-this-core']);

        $r = $this->upgrade()->apply($a);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Core has changed', $r['reason']);
        $this->assertFalse($this->upgrade()->lock()->isLocked(), 'nothing was reserved');
    }

    public function test_an_upgrade_cannot_start_while_a_lifecycle_operation_runs_in_another_process(): void
    {
        $gate = storage_path('app/tncms-installer-locks/core-upgrade.gate');
        File::ensureDirectoryExists(dirname($gate));
        $script = $this->root().'/child-gate.php';
        file_put_contents($script, '<?php $h = fopen($argv[1], "c"); flock($h, LOCK_SH); file_put_contents($argv[2].".ready", "1");'
            .' for ($i = 0; $i < 1200 && ! is_file($argv[2].".go"); $i++) { usleep(100000); }');
        $this->child = new Process([...ChildPhp::command(), $script, $gate, $this->root().'/sync']);
        $this->child->start();
        for ($i = 0; $i < 300 && ! is_file($this->root().'/sync.ready'); $i++) {
            usleep(100000);
        }
        $this->assertFileExists($this->root().'/sync.ready');

        // The real site manager (gate on this app's storage path), on the fixture root's state.
        $mgr = new UpgradeManager($this->root().'/site', null, null, static fn () => throw new \RuntimeException('no db'));
        $id = UpgradeId::generate();
        $mgr->store()->create($id, ['status' => UpgradeState::PREFLIGHT_PASSED]);
        $r = $mgr->runBackup($id);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('extension is being installed', $r['reason']);
        $this->assertFalse($mgr->lock()->isLocked(), 'the refused backup left no reservation');

        touch($this->root().'/sync.go');
        $this->child->wait();
    }
}
