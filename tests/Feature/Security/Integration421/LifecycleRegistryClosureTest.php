<?php

declare(strict_types=1);

namespace Tests\Feature\Security\Integration421;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * ExtensionManager::activatePlugin() and
 * deactivatePlugin() run through the one locked and journaled plugin lifecycle, and the registry
 * primitives refuse to change the active set outside a lifecycle operation that holds the plugin's lock
 * and has a `started` journal row. Contention is exercised with an INDEPENDENT process holding the lock
 * behind a deterministic ready barrier.
 */
final class LifecycleRegistryClosureTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-421-h01-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        File::ensureDirectoryExists($this->root());
        config(['cms.paths.plugins' => $this->root()]);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    /** @param  'ok'|'migration_fails'  $migration */
    private function plugin(string $slug, string $migration = 'none'): string
    {
        $dir = $this->root().DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir);
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'H01 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'H01']));
        if ($migration !== 'none') {
            $this->migration($slug, $migration === 'migration_fails');
        }
        app('cms.extension')->flushRegistry();

        return $dir;
    }

    private function migration(string $slug, bool $fail, string $stamp = '000001'): void
    {
        $table = str_replace('-', '_', $slug).'_rows';
        File::deleteDirectory($this->root()."/{$slug}/database/migrations");
        File::ensureDirectoryExists($this->root()."/{$slug}/database/migrations");
        $throw = $fail ? "throw new \\RuntimeException('h01 migration failure');" : '';
        File::put($this->root()."/{$slug}/database/migrations/2026_12_09_{$stamp}_create_{$table}.php", "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { {$throw} Schema::create('{$table}', function (\$t) { \$t->id(); }); }\n    public function down(): void { Schema::dropIfExists('{$table}'); }\n};\n");
    }

    private ?LifecycleActor $superAdmin = null;

    /** One recently authenticated Super Administrator per test (re-authentication is per session). */
    private function superAdmin(): LifecycleActor
    {
        if ($this->superAdmin === null) {
            $sa = $this->userWithRole('super-admin');
            $this->reauth($sa);
            $this->superAdmin = LifecycleActor::user($sa);
        }

        return $this->superAdmin;
    }

    private function active(string $slug): bool
    {
        $list = (array) json_decode((string) DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->value('value'), true);

        return in_array($slug, $list, true);
    }

    private function activate(string $slug): void
    {
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->superAdmin())->success);
        $this->assertTrue($this->active($slug));
    }

    /** @return list<array{outcome:string, reason:?string, state:array<string,mixed>}> */
    private function rows(string $action, string $slug): array
    {
        return DB::table('cms_security_events')->where('action', $action)->orderBy('id')->get()
            ->map(static fn ($r): array => ['outcome' => (string) $r->outcome, 'reason' => $r->reason_code, 'state' => (array) json_decode((string) $r->after_state, true)])
            ->filter(static fn (array $r): bool => ($r['state']['target'] ?? null) === $slug)->values()->all();
    }

    /** Every `started` row has exactly one terminal row with the same operation id. */
    private function assertJournalCorrelated(string $action, string $slug): void
    {
        $rows = $this->rows($action, $slug);
        $started = array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'started');
        foreach ($started as $s) {
            $id = $s['state']['operation_id'];
            $terminal = array_filter($rows, static fn (array $r): bool => $r['outcome'] !== 'started' && ($r['state']['operation_id'] ?? null) === $id);
            $this->assertCount(1, $terminal, "operation {$id} has exactly one terminal row");
        }
    }

    /** Run $check while an independent PHP process holds the operation lock of $slug. */
    private function whileHeldElsewhere(string $slug, \Closure $check): void
    {
        $ready = $this->root().DIRECTORY_SEPARATOR.'ready-'.$slug;
        $holder = new Process([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); touch($argv[2]); sleep(30);', ExtensionInstallTransaction::lockPathFor($this->root(), $slug), $ready]);
        $holder->start();

        try {
            for ($i = 0; $i < 150 && ! is_file($ready); $i++) {
                usleep(100_000);
            }
            $this->assertFileExists($ready, 'the independent process holds the plugin lock');
            $check();
        } finally {
            $holder->stop(0);
        }
    }

    private function busy(string $action, string $slug): int
    {
        return count(array_filter($this->rows($action, $slug), static fn (array $r): bool => ($r['state']['stage'] ?? null) === 'busy'));
    }

    // ---- 1. same plugin: activate vs deactivate --------------------------------------------------

    public function test_facade_deactivation_is_refused_while_another_process_holds_the_plugin(): void
    {
        $this->plugin('h1-same');
        $this->activate('h1-same');

        $this->whileHeldElsewhere('h1-same', function (): void {
            $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-same', $this->superAdmin()));
            $this->assertTrue($this->active('h1-same'), 'the active set is unchanged while another operation holds the plugin');
            $this->assertSame(1, $this->busy('plugin.deactivate', 'h1-same'), 'the refusal is journaled as busy');
        });

        $this->assertTrue(app('cms.extension')->deactivatePlugin('h1-same', $this->superAdmin()), 'released: the deactivation runs');
        $this->assertFalse($this->active('h1-same'));
        $this->assertSame(1, count(array_filter($this->rows('plugin.deactivate', 'h1-same'), static fn (array $r): bool => $r['outcome'] === 'succeeded')));
        $this->assertJournalCorrelated('plugin.deactivate', 'h1-same');
    }

    public function test_facade_activation_is_refused_while_another_process_holds_the_plugin(): void
    {
        $this->plugin('h1-act');

        $this->whileHeldElsewhere('h1-act', function (): void {
            $this->assertFalse(app('cms.extension')->activatePlugin('h1-act', $this->superAdmin()));
            $this->assertFalse($this->active('h1-act'));
            $this->assertSame(1, $this->busy('plugin.activate', 'h1-act'));
        });
    }

    // ---- 2. activate vs delete; 3. deactivate vs uninstall ---------------------------------------

    public function test_activation_and_deletion_of_the_same_plugin_exclude_each_other(): void
    {
        $dir = $this->plugin('h1-del');

        $this->whileHeldElsewhere('h1-del', function () use ($dir): void {
            $this->assertFalse(app('cms.extension')->activatePlugin('h1-del', $this->superAdmin()));
            $this->assertFalse(app('cms.extension_installer')->deletePlugin('h1-del', $this->superAdmin())->success);
            $this->assertDirectoryExists($dir);
            $this->assertFalse($this->active('h1-del'));
        });

        // Serialized, they compose: activated, then deletion is refused because it is active.
        $this->activate('h1-del');
        $this->assertFalse(app('cms.extension_installer')->deletePlugin('h1-del', $this->superAdmin())->success);
        $this->assertDirectoryExists($dir);
    }

    public function test_deactivation_and_uninstall_of_the_same_plugin_exclude_each_other(): void
    {
        $dir = $this->plugin('h1-uni');
        $this->activate('h1-uni');

        $this->whileHeldElsewhere('h1-uni', function () use ($dir): void {
            $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-uni', $this->superAdmin()));
            $this->assertFalse(app('cms.plugin_lifecycle')->uninstall('h1-uni', false, $this->superAdmin())->success);
            $this->assertTrue($this->active('h1-uni'));
            $this->assertDirectoryExists($dir);
        });

        $this->assertTrue(app('cms.extension')->deactivatePlugin('h1-uni', $this->superAdmin()));
        $this->assertTrue(app('cms.plugin_lifecycle')->uninstall('h1-uni', false, $this->superAdmin())->success);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertJournalCorrelated('plugin.deactivate', 'h1-uni');
        $this->assertJournalCorrelated('plugin.delete', 'h1-uni');
    }

    // ---- 4. different plugins; 5. lock contention ------------------------------------------------

    public function test_a_held_plugin_does_not_block_an_operation_on_a_different_plugin(): void
    {
        $this->plugin('h1-a');
        $this->plugin('h1-b');
        $this->activate('h1-a');
        $this->activate('h1-b');

        $this->whileHeldElsewhere('h1-a', function (): void {
            $this->assertTrue(app('cms.extension')->deactivatePlugin('h1-b', $this->superAdmin()));
            $this->assertFalse($this->active('h1-b'));
            $this->assertTrue($this->active('h1-a'), 'the held plugin is untouched');
            $this->assertSame(0, $this->busy('plugin.deactivate', 'h1-b'));
        });
    }

    public function test_contention_refusals_never_write_a_started_row_and_never_report_success(): void
    {
        $this->plugin('h1-busy');
        $this->activate('h1-busy');
        $before = count($this->rows('plugin.deactivate', 'h1-busy'));

        $this->whileHeldElsewhere('h1-busy', function (): void {
            for ($i = 0; $i < 3; $i++) {
                $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-busy', $this->superAdmin()));
            }
        });

        $rows = array_slice($this->rows('plugin.deactivate', 'h1-busy'), $before);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame('failed', $row['outcome']);
            $this->assertSame('no_change', $row['reason']);
        }
        $this->assertTrue($this->active('h1-busy'));
    }

    // ---- 6. audit unavailable; 13. never success without committed audit / state ---------------

    public function test_facade_deactivation_changes_nothing_when_the_audit_journal_is_unavailable(): void
    {
        $this->plugin('h1-audit');
        $this->activate('h1-audit');
        $fail = true;
        $this->failAuditInserts($fail);

        $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-audit', $this->superAdmin()));
        $fail = false;

        $this->assertTrue($this->active('h1-audit'), 'no audit, no state change');
    }

    public function test_a_deactivation_whose_outcome_cannot_be_audited_is_not_reported_as_success(): void
    {
        $this->plugin('h1-fin');
        $this->activate('h1-fin');
        $this->armFault('h01_fail_finish');

        try {
            $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-fin', $this->superAdmin()));
            $this->assertSame(1, count(array_filter($this->rows('plugin.deactivate', 'h1-fin'), static fn (array $r): bool => $r['outcome'] === 'started')), 'the started row stays open for operator review');
        } finally {
            $this->disarmFault('h01_fail_finish');
        }
        $this->assertNothingCommitted('h1-fin');
    }

    public function test_a_deactivation_whose_state_change_is_not_committed_reports_failure_and_journals_no_change(): void
    {
        $this->plugin('h1-state');
        $this->activate('h1-state');
        $this->armFault('h01_fail_state');

        try {
            $ok = app('cms.extension')->deactivatePlugin('h1-state', $this->superAdmin());
            $this->assertFalse($ok);
        } catch (\Throwable) {
            // A thrown failure is also not a success.
        }
        $this->disarmFault('h01_fail_state');

        $this->assertTrue($this->active('h1-state'));
        $rows = $this->rows('plugin.deactivate', 'h1-state');
        $this->assertCount(1, array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'started'), 'the operation started');
        $failed = array_values(array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'failed'));
        $this->assertCount(1, $failed, 'and has exactly one terminal row');
        $this->assertSame('no_change', $failed[0]['reason'], 'the registry write rolled back: nothing changed');
        $this->assertSame([], array_values(array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'succeeded')));
        $this->assertJournalCorrelated('plugin.deactivate', 'h1-state');
        $this->assertNothingCommitted('h1-state');
    }

    /**
     * BEFORE triggers that make the database itself reject the matching write (SQLite RAISE, MySQL/MariaDB SIGNAL).
     *
     * @return array<string, array{0:string, 1:string, 2:string, 3:string}> name => [event, table, condition, message]
     */
    private function faultTriggers(): array
    {
        return [
            'h01_fail_finish' => ['INSERT', 'cms_security_events', "NEW.action = 'plugin.deactivate' AND NEW.outcome = 'succeeded'", 'h01 audit outage'],
            'h01_fail_state' => ['UPDATE', 'cms_settings', 'NEW.'.DB::getQueryGrammar()->wrap('key')." = 'active_plugins'", 'h01 state outage'],
        ];
    }

    /**
     * SQLite: DDL is transactional, so the trigger is created inside the test transaction and rolls back with it.
     * MySQL/MariaDB: DDL commits implicitly, so the test connection never runs any. The triggers are owned by
     * {@see afterRefreshingDatabase()} and armed per session here, with a user variable only this connection sees.
     */
    private function armFault(string $name): void
    {
        [$event, $table, $when, $message] = $this->faultTriggers()[$name];
        DB::unprepared(DB::getDriverName() === 'sqlite'
            ? "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            : "SET @{$name} = 1");
    }

    private function disarmFault(string $name): void
    {
        DB::unprepared(DB::getDriverName() === 'sqlite' ? "DROP TRIGGER IF EXISTS {$name}" : "SET @{$name} = NULL");
    }

    /**
     * MySQL/MariaDB: create the (unarmed) fault triggers on an independent connection after RefreshDatabase opened
     * the test transaction and before the test touches a table, and drop them there after that transaction rolled
     * back. The test's own connection therefore never commits, and an interrupted run leaves at most inert triggers
     * that the next run's migrate:fresh removes with their tables.
     */
    protected function afterRefreshingDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $this->dropFaultTriggers();
        foreach ($this->faultTriggers() as $name => [$event, $table, $when, $message]) {
            $this->independent()->unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF @{$name} = 1 AND {$when} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END");
        }
        // Registered after RefreshDatabase's rollback callback, so it runs once the test connection is rolled back.
        $this->beforeApplicationDestroyed(function (): void {
            $this->dropFaultTriggers();
            DB::purge($this->independent()->getName());
        });
    }

    private function dropFaultTriggers(): void
    {
        foreach (array_keys($this->faultTriggers()) as $name) {
            $this->independent()->unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
    }

    /** A second connection to the test database, outside the test transaction. */
    private function independent(): \Illuminate\Database\Connection
    {
        $name = DB::getDefaultConnection().'_h01_independent';
        config(["database.connections.{$name}" => config('database.connections.'.DB::getDefaultConnection())]);

        return DB::connection($name);
    }

    /** MySQL/MariaDB: an independent connection sees none of this test's writes, i.e. the test committed nothing. */
    private function assertNothingCommitted(string $slug): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $this->assertSame(0, $this->independent()->table('cms_security_events')->where('after_state', 'like', "%{$slug}%")->count(), 'no journal row of this test is committed');
        $this->assertSame(0, $this->independent()->table('cms_settings')->where('key', 'active_plugins')->where('value', 'like', "%{$slug}%")->count(), 'no registry state of this test is committed');
    }

    // ---- 7./8. failure after start, partial failure and recovery ---------------------------------

    public function test_a_failure_after_start_is_journaled_partial_and_a_later_success_is_recorded_as_recovered(): void
    {
        $this->plugin('h1-rec', 'migration_fails');

        $this->assertFalse(app('cms.extension')->activatePlugin('h1-rec', $this->superAdmin()));
        $this->assertFalse($this->active('h1-rec'));
        $failed = array_values(array_filter($this->rows('plugin.activate', 'h1-rec'), static fn (array $r): bool => $r['outcome'] === 'failed'));
        $this->assertCount(1, $failed);
        $this->assertSame('partial', $failed[0]['reason']);

        // The operator ships a corrected migration (a new path: Laravel's migrator caches a required file per process).
        $this->migration('h1-rec', false, '000002');
        $retry = app('cms.plugin_lifecycle')->activate('h1-rec', $this->superAdmin());
        $this->assertTrue($retry->success, (string) $retry->message);
        $this->assertTrue($this->active('h1-rec'));
        $ok = array_values(array_filter($this->rows('plugin.activate', 'h1-rec'), static fn (array $r): bool => $r['outcome'] === 'succeeded'));
        $this->assertSame('recovered', $ok[0]['reason']);
        $this->assertJournalCorrelated('plugin.activate', 'h1-rec');
    }

    // ---- 9./10. unauthorized and missing actor ---------------------------------------------------

    public function test_an_unauthorized_or_missing_actor_is_refused_before_any_journal_row(): void
    {
        $this->plugin('h1-auth');
        $this->activate('h1-auth');
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);
        $before = DB::table('cms_security_events')->where('outcome', 'started')->count();

        $this->assertRefused('not_super_admin', fn () => app('cms.extension')->deactivatePlugin('h1-auth', LifecycleActor::user($admin)));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension')->deactivatePlugin('h1-auth'));
        $this->assertRefused('not_super_admin', fn () => app('cms.extension')->markPluginInactive('h1-auth', LifecycleActor::user($admin)));
        $this->assertRefused('lifecycle_actor_required', fn () => app('cms.extension')->markPluginActive('h1-auth'));

        $this->assertTrue($this->active('h1-auth'));
        $this->assertSame($before, DB::table('cms_security_events')->where('outcome', 'started')->count());
    }

    // ---- 11. duplicate operation -----------------------------------------------------------------

    public function test_a_duplicate_operation_is_an_idempotent_journaled_no_change(): void
    {
        $this->plugin('h1-dup');
        $this->activate('h1-dup');

        $this->assertTrue(app('cms.extension')->activatePlugin('h1-dup', $this->superAdmin()), 'already active');
        $this->assertTrue(app('cms.extension')->deactivatePlugin('h1-dup', $this->superAdmin()));
        $this->assertFalse(app('cms.extension')->deactivatePlugin('h1-dup', $this->superAdmin()), 'already inactive: nothing to do');

        $this->assertSame(['succeeded', 'failed'], array_values(array_map(static fn (array $r): string => $r['outcome'], array_filter($this->rows('plugin.deactivate', 'h1-dup'), static fn (array $r): bool => $r['outcome'] !== 'started'))));
        $this->assertSame('no_change', array_values(array_filter($this->rows('plugin.deactivate', 'h1-dup'), static fn (array $r): bool => $r['outcome'] === 'failed'))[0]['reason']);
        $this->assertJournalCorrelated('plugin.deactivate', 'h1-dup');
        $this->assertJournalCorrelated('plugin.activate', 'h1-dup');
    }

    // ---- 12. nested lifecycle invocation; primitives outside a lifecycle operation --------------

    public function test_a_nested_lifecycle_call_on_the_same_plugin_is_refused_as_busy_without_deadlock(): void
    {
        $this->plugin('h1-nest');
        $this->activate('h1-nest');
        $inner = null;
        add_action('cms.plugin.before_deactivate', function () use (&$inner): void {
            $inner = app('cms.extension')->activatePlugin('h1-nest', $this->superAdmin());
        });

        $this->assertTrue(app('cms.extension')->deactivatePlugin('h1-nest', $this->superAdmin()), 'the outer operation completes');

        $this->assertFalse($inner, 'the nested operation on the same plugin is refused');
        $this->assertFalse($this->active('h1-nest'));
        $this->assertSame(1, $this->busy('plugin.activate', 'h1-nest'));
        $this->assertJournalCorrelated('plugin.deactivate', 'h1-nest');
    }

    public function test_the_registry_primitives_refuse_outside_a_locked_journaled_lifecycle_operation(): void
    {
        $this->plugin('h1-prim');
        $sa = $this->superAdmin();

        $this->assertRefused('lifecycle_operation_required', fn () => app('cms.extension')->markPluginActive('h1-prim', $sa));
        $this->assertFalse($this->active('h1-prim'));

        $this->activate('h1-prim');
        $this->assertRefused('lifecycle_operation_required', fn () => app('cms.extension')->markPluginInactive('h1-prim', $sa));

        // Holding the plugin lock alone is not enough: a `started` journal row is required too.
        $this->assertRefused('lifecycle_operation_required', fn () => ExtensionInstallTransaction::exclusively($this->root(), ['h1-prim'], fn () => app('cms.extension')->markPluginInactive('h1-prim', $sa)));
        $this->assertTrue($this->active('h1-prim'));

        // An open journal row alone is not enough either: the plugin lock is required too.
        $journal = app(\TheNguyen\CMS\Security\LifecycleJournal::class);
        $id = $journal->begin($sa, 'plugin.deactivate', 'h1-prim');
        $this->assertTrue($journal->isOpen('plugin.deactivate', 'h1-prim'));
        $this->assertRefused('lifecycle_operation_required', fn () => app('cms.extension')->markPluginInactive('h1-prim', $sa));
        $journal->finish($sa, 'plugin.deactivate', 'h1-prim', $id, false, 'no_change');

        // The lock and a journal row for another operation, or for another plugin, do not count.
        $this->plugin('h1-other');
        $wrongOp = $journal->begin($sa, 'plugin.activate', 'h1-prim');
        $wrongSlug = $journal->begin($sa, 'plugin.deactivate', 'h1-other');
        $this->assertRefused('lifecycle_operation_required', fn () => ExtensionInstallTransaction::exclusively($this->root(), ['h1-prim'], fn () => app('cms.extension')->markPluginInactive('h1-prim', $sa)));
        $journal->finish($sa, 'plugin.activate', 'h1-prim', $wrongOp, false, 'no_change');
        $journal->finish($sa, 'plugin.deactivate', 'h1-other', $wrongSlug, false, 'no_change');

        // Lock and matching journal row together: the primitive runs (this is what the lifecycle does).
        $ok = ExtensionInstallTransaction::exclusively($this->root(), ['h1-prim'], function () use ($journal, $sa): bool {
            $id = $journal->begin($sa, 'plugin.deactivate', 'h1-prim');
            $done = app('cms.extension')->markPluginInactive('h1-prim', $sa);
            $journal->finish($sa, 'plugin.deactivate', 'h1-prim', $id, $done);

            return $done;
        });
        $this->assertTrue($ok);
        $this->assertFalse($this->active('h1-prim'));
        $this->assertFalse($journal->isOpen('plugin.deactivate', 'h1-prim'), 'finish closes the operation');
    }
}
