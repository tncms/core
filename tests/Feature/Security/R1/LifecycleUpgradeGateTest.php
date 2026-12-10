<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;
use TheNguyen\CMS\Upgrade\UpgradeId;
use TheNguyen\CMS\Upgrade\UpgradeManager;
use TheNguyen\CMS\Upgrade\UpgradeState;

/**
 * Extension lifecycle and a Core upgrade never overlap. The upgrade's rollback restores
 * a database snapshot, which would silently undo a lifecycle change made inside its window.
 */
final class LifecycleUpgradeGateTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-h1-gate-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root().'/plugins']);

        foreach (['ga', 'gb'] as $slug) {
            File::ensureDirectoryExists($this->root().'/plugins/'.$slug);
            File::put($this->root().'/plugins/'.$slug.'/plugin.json', (string) json_encode(['name' => 'H1 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'H1']));
        }

        $this->app->instance('cms.upgrade', new UpgradeManager($this->root().'/site'));
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function actor(): LifecycleActor
    {
        return LifecycleActor::system(SystemContext::console('h1-gate-test'));
    }

    private function committedActive(): array
    {
        return (array) json_decode((string) DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->value('value'), true);
    }

    private function journal(string $target): array
    {
        return DB::table('cms_security_events')->where('target_type', 'extension')->orderBy('id')->get()
            ->filter(fn ($r): bool => (json_decode((string) $r->after_state, true)['target'] ?? null) === $target)
            ->map(fn ($r): string => $r->action.' '.$r->outcome.($r->reason_code ? '/'.$r->reason_code : ''))
            ->values()->all();
    }

    private function verifiedUpgrade(): string
    {
        $id = UpgradeId::generate();
        app('cms.upgrade')->store()->create($id, ['status' => UpgradeState::BACKUP_VERIFIED]);

        return $id;
    }

    public function test_lifecycle_is_refused_while_a_core_upgrade_holds_its_lock(): void
    {
        $lifecycle = app('cms.plugin_lifecycle');
        $this->assertTrue($lifecycle->activate('gb', $this->actor())->success);
        $this->assertTrue(app('cms.upgrade')->lock()->acquire('h1-upgrade'));

        $this->assertFalse($lifecycle->activate('ga', $this->actor())->success);
        $this->assertFalse($lifecycle->deactivate('gb', $this->actor()));
        $this->assertFalse(app('cms.extension_installer')->deletePlugin('ga', actor: $this->actor())->success);

        $this->assertSame(['gb'], $this->committedActive());
        $this->assertDirectoryExists($this->root().'/plugins/ga');
        // Refused before anything started: terminal rows only.
        $this->assertSame(['plugin.activate failed/no_change', 'plugin.delete failed/no_change'], $this->journal('ga'));

        // The upgrade ends (commit, recovery or discard release the lock): lifecycle resumes.
        app('cms.upgrade')->lock()->release('h1-upgrade');
        $this->assertTrue($lifecycle->activate('ga', $this->actor())->success);
        $this->assertSame(['gb', 'ga'], $this->committedActive());
    }

    /**
     * recover() releases the reservation even when its outcome is RECOVERY_REQUIRED, so
     * the gate also refuses while any attempt still needs recovery; a finished attempt does not block.
     */
    public function test_lifecycle_and_commands_stay_paused_while_an_attempt_needs_recovery_without_a_reservation(): void
    {
        $lifecycle = app('cms.plugin_lifecycle');
        $done = UpgradeId::generate();
        app('cms.upgrade')->store()->create($done, ['status' => UpgradeState::COMPLETED]);
        $this->assertTrue($lifecycle->activate('gb', $this->actor())->success, 'a completed attempt never blocks');

        $stuck = UpgradeId::generate();
        app('cms.upgrade')->store()->create($stuck, ['status' => UpgradeState::FAILED, 'outcome' => \TheNguyen\CMS\Upgrade\UpgradeOutcome::RECOVERY_REQUIRED]);
        $this->assertFalse(app('cms.upgrade')->lock()->isLocked(), 'precondition: no reservation');
        $this->assertSame($stuck, app('cms.upgrade')->blockingRecovery());

        $this->assertFalse($lifecycle->activate('ga', $this->actor())->success);
        $this->assertFalse($lifecycle->deactivate('gb', $this->actor()));
        try {
            \TheNguyen\CMS\Providers\CmsServiceProvider::enterCommandCoordination('migrate');
            $this->fail('migrate must be refused while an attempt needs recovery');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('needs recovery', $e->getMessage());
        } finally {
            \TheNguyen\CMS\Providers\CmsServiceProvider::leaveCommandCoordination('migrate');
        }
        $this->assertSame(['gb'], $this->committedActive());

        // Resolved (recovered or discarded): lifecycle resumes.
        app('cms.upgrade')->store()->patch($stuck, ['outcome' => \TheNguyen\CMS\Upgrade\UpgradeOutcome::ROLLED_BACK_VERIFIED]);
        $this->assertNull(app('cms.upgrade')->blockingRecovery());
        $this->assertTrue($lifecycle->activate('ga', $this->actor())->success);
    }

    public function test_the_upgrade_does_not_start_while_a_lifecycle_operation_is_in_flight(): void
    {
        $id = $this->verifiedUpgrade();

        $result = ExtensionInstallTransaction::exclusively($this->root().'/plugins', ['ga'], function () use ($id): array {
            $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet());

            return app('cms.upgrade')->apply($id);
        });

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('extension is being installed', $result['reason']);
        // Nothing was changed: the upgrade is still awaiting its apply, and the lock apply() took is gone.
        $this->assertSame(UpgradeState::BACKUP_VERIFIED, app('cms.upgrade')->store()->load($id)['status']);
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
        $this->assertFalse(app('cms.upgrade')->lock()->isLocked());
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
    }

    public function test_a_refused_apply_keeps_the_backup_lock_without_marking_itself_running(): void
    {
        $id = $this->verifiedUpgrade();
        $upgrade = app('cms.upgrade');

        // The lifecycle operation started first; the backup step took the upgrade lock meanwhile.
        $result = ExtensionInstallTransaction::exclusively($this->root().'/plugins', ['ga'], function () use ($upgrade, $id): array {
            $this->assertTrue($upgrade->lock()->acquire($id));

            return $upgrade->apply($id);
        });

        $this->assertFalse($result['ok']);
        $this->assertTrue($upgrade->lock()->isOwnedBy($id));
        $this->assertArrayNotHasKey('heartbeat_at', (array) $upgrade->lock()->owner());
        $this->assertFalse($upgrade->applyRunning($id));
        // So the operator can still abandon it, which frees lifecycle again.
        $this->assertTrue($upgrade->discard($id)['ok']);
        $this->assertFalse($upgrade->lock()->isLocked());
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
    }

    public function test_the_backup_snapshot_is_not_taken_while_a_lifecycle_operation_is_in_flight(): void
    {
        $id = UpgradeId::generate();
        $upgrade = app('cms.upgrade');
        $upgrade->store()->create($id, ['status' => UpgradeState::PREFLIGHT_PASSED]);

        $result = ExtensionInstallTransaction::exclusively($this->root().'/plugins', ['ga'], fn (): array => $upgrade->runBackup($id));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('extension is being installed', $result['reason']);
        $this->assertSame(UpgradeState::PREFLIGHT_PASSED, $upgrade->store()->load($id)['status']);
        $this->assertFalse($upgrade->lock()->isLocked());
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
    }

    public function test_a_refused_backup_retry_keeps_the_lock_it_already_held(): void
    {
        $id = UpgradeId::generate();
        $upgrade = app('cms.upgrade');
        $upgrade->store()->create($id, ['status' => UpgradeState::BACKUP_STARTED]);

        // An operation is in flight; the lock is held from the first backup attempt and the retry is refused.
        $result = ExtensionInstallTransaction::exclusively($this->root().'/plugins', ['ga'], function () use ($upgrade, $id): array {
            $this->assertTrue($upgrade->lock()->acquire($id));

            return $upgrade->runBackup($id);
        });

        $this->assertFalse($result['ok']);
        $this->assertTrue($upgrade->lock()->isOwnedBy($id));
        $this->assertSame(UpgradeState::BACKUP_STARTED, $upgrade->store()->load($id)['status']);
    }

    public function test_the_gate_is_free_when_nothing_runs(): void
    {
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());
    }

    /**
     * A ZIP install takes the slug lock inside its archive lock. A backup that locks and
     * is refused in that instant must not make the inner entry fail: the held gate already keeps it out.
     */
    public function test_a_nested_entry_is_not_refused_by_a_transient_upgrade_lock(): void
    {
        $upgrade = app('cms.upgrade');

        $inner = ExtensionInstallTransaction::exclusively($this->root().'/plugins#archive', ['h2.zip'], function () use ($upgrade): bool {
            $this->assertTrue($upgrade->lock()->acquire('h2-transient'));

            try {
                $this->assertFalse(ExtensionInstallTransaction::lifecycleIsQuiet());
                $txn = ExtensionInstallTransaction::begin(new \TheNguyen\CMS\Services\ExtensionInstallFilesystem, $this->root().'/plugins', 'gb');
                $txn->rollback();

                return ExtensionInstallTransaction::exclusively($this->root().'/plugins', ['ga'], fn (): bool => true);
            } finally {
                $upgrade->lock()->release('h2-transient');
            }
        });

        $this->assertTrue($inner);
        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet());

        // Only re-entry skips the check: a new top-level operation is still refused under the lock.
        $this->assertTrue($upgrade->lock()->acquire('h2-after'));
        $this->assertFalse(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
        $upgrade->lock()->release('h2-after');
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
    }

    /** H2 review: the per-process gate depth never outlives a failed operation, nested or not. */
    public function test_the_gate_is_released_when_an_operation_throws_at_any_depth(): void
    {
        $root = $this->root().'/plugins';

        try {
            ExtensionInstallTransaction::exclusively($root, ['ga'], static function () use ($root): void {
                ExtensionInstallTransaction::exclusively($root, ['gb'], static fn () => throw new \RuntimeException('inner'));
            });
            $this->fail('the inner failure propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame('inner', $e->getMessage());
        }

        $this->assertTrue(ExtensionInstallTransaction::lifecycleIsQuiet(), 'no shared hold leaked');

        // A later top-level entry runs the full upgrade check again.
        $upgrade = app('cms.upgrade');
        $this->assertTrue($upgrade->lock()->acquire('h2-review'));
        $this->assertFalse(app('cms.plugin_lifecycle')->activate('ga', $this->actor())->success);
        $upgrade->lock()->release('h2-review');
    }
}
