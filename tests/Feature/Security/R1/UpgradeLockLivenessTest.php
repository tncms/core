<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Upgrade\UpgradeId;
use TheNguyen\CMS\Upgrade\UpgradeLock;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeState;

/**
 * The Core upgrade lock is a durable record (it must span the backup → apply requests),
 * not an OS lock. These tests pin how it behaves when its owner is gone, stalled or still running, and
 * that extension lifecycle stays fail-closed (paused) until an operator resolves the upgrade.
 */
final class UpgradeLockLivenessTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-h2-liveness-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root().'/plugins']);
        File::ensureDirectoryExists($this->root().'/plugins/la');
        File::put($this->root().'/plugins/la/plugin.json', (string) json_encode(['name' => 'H2 la', 'slug' => 'la', 'version' => '1.0.0', 'author' => 'H2']));
        $this->app->instance('cms.upgrade', new UpgradeManager($this->root().'/site'));
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function upgrade(): UpgradeManager
    {
        return app('cms.upgrade');
    }

    private function activate(): bool
    {
        return app('cms.plugin_lifecycle')->activate('la', LifecycleActor::system(SystemContext::console('h2-liveness')))->success;
    }

    private function attempt(string $status = UpgradeState::BACKUP_VERIFIED): string
    {
        $id = UpgradeId::generate();
        $this->upgrade()->store()->create($id, ['status' => $status]);

        return $id;
    }

    /** Make the lock record look as if its owner last showed progress $seconds ago. */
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

    public function test_a_terminated_upgrade_process_leaves_lifecycle_paused_until_the_operator_discards(): void
    {
        $id = $this->attempt();
        $lockRoot = dirname($this->upgrade()->lock()->path());
        $child = new Process([PHP_BINARY, '-r', 'require $argv[1]; $l = new TheNguyen\CMS\Upgrade\UpgradeLock($argv[2]); exit($l->acquire($argv[3]) ? 0 : 9);', base_path('vendor/autoload.php'), $lockRoot, $id]);
        $child->run();
        $this->assertSame(0, $child->getExitCode(), $child->getErrorOutput());

        // The process is gone; the record stays (it is not an OS lock), and it is not stale yet.
        $this->assertTrue($this->upgrade()->lock()->isLocked());
        $this->assertFalse($this->upgrade()->lock()->isStale());
        $this->assertFalse($this->activate(), 'fail-closed: lifecycle paused');
        $this->assertFalse($this->upgrade()->lock()->acquire('h2-second'), 'no second upgrade enters');

        // The backup-held lock has no heartbeat: the attempt is not running, so the operator may discard it.
        $this->assertFalse($this->upgrade()->applyRunning($id));
        $this->assertTrue($this->upgrade()->discard($id)['ok']);
        $this->assertFalse($this->upgrade()->lock()->isLocked());
        $this->assertTrue($this->activate(), 'lifecycle resumes after the operator resolved the upgrade');
    }

    public function test_a_live_heart_beating_owner_is_never_taken_over(): void
    {
        $id = $this->attempt(UpgradeState::MAINTENANCE);
        $this->assertTrue($this->upgrade()->lock()->acquire($id));
        $this->upgrade()->lock()->touch($id);
        $before = (string) file_get_contents($this->upgrade()->lock()->path());

        $this->assertTrue($this->upgrade()->applyRunning($id));
        $this->assertFalse($this->upgrade()->lock()->acquire('h2-other'));
        $this->assertFalse($this->upgrade()->discard($id)['ok'], 'discard refused while the apply runs');
        $this->assertSame($before, (string) file_get_contents($this->upgrade()->lock()->path()), 'identity never replaced');
        $this->assertFalse($this->activate());
    }

    public function test_an_expired_record_stays_fail_closed_for_lifecycle_until_reclaimed_or_discarded(): void
    {
        $id = $this->attempt();
        $this->assertTrue($this->upgrade()->lock()->acquire($id));
        $this->upgrade()->lock()->touch($id);
        $this->age(UpgradeLock::STALE_AFTER + 60);

        $this->assertTrue($this->upgrade()->lock()->isStale());
        $this->assertFalse($this->activate(), 'a stale record still pauses lifecycle: the attempt may need recovery');
        $this->assertFalse($this->upgrade()->applyRunning($id));
        $this->assertTrue($this->upgrade()->discard($id)['ok']);
        $this->assertTrue($this->activate());
    }

    /**
     * Pre-existing finding: liveness is judged only by the record's age. An owner
     * that is alive but stalled longer than the TTL is treated as gone: another upgrade reclaims the lock,
     * and the stalled owner's next heartbeat is silently ignored, so it cannot tell it lost the lock.
     */
    public function test_a_stalled_live_owner_past_the_ttl_is_reclaimed_and_cannot_notice(): void
    {
        $first = $this->attempt(UpgradeState::MAINTENANCE);
        $this->assertTrue($this->upgrade()->lock()->acquire($first));
        $this->upgrade()->lock()->touch($first);
        $this->age(UpgradeLock::STALE_AFTER + 60); // the owner is suspended, not dead

        $this->assertTrue($this->upgrade()->lock()->acquire('h2-reclaimer'));
        $this->upgrade()->lock()->touch($first); // the stalled owner wakes up
        $this->assertTrue($this->upgrade()->lock()->isOwnedBy('h2-reclaimer'));
        $this->assertFalse($this->upgrade()->lock()->isOwnedBy($first));
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'like', 'plugin.%')->count());
    }
}
