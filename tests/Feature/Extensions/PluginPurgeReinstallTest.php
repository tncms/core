<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Support\PluginUninstallResult;

/**
 * Purge and reinstall: a purge drops the plugin's tables through its own uninstaller; Core then forgets exactly that
 * plugin's migration records, so a reinstall recreates the schema. Keep-data uninstall keeps them.
 * Every case asserts the real database state (tables, rows, migration records, audit rows).
 */
final class PluginPurgeReinstallTest extends TestCase
{
    use PluginDependencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__pdu_uninstall'] = [];
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    // ---- fixtures ------------------------------------------------------------------------

    /** A plugin whose migrations create $tables (unguarded: a second run would fail) and whose purge drops them. */
    private function purgeable(string $slug, array $tables, array $extra = [], bool $purgeThrows = false, array $manifest = []): string
    {
        $files = $extra;
        foreach (array_values($tables) as $i => $table) {
            $files['database/migrations/2026_12_12_00000'.($i + 1).'_create_'.$table.'.php'] = $this->createTable($table);
        }
        $drops = implode('', array_map(static fn (string $t): string => "\\Illuminate\\Support\\Facades\\Schema::dropIfExists('{$t}');", $tables));
        $throw = $purgeThrows ? "if (\$purgeData && empty(\$GLOBALS['__pdu_allow'])) { throw new \\RuntimeException('purge exploded'); }" : '';
        $ns = 'Plugins\\'.$this->studly($slug);
        $files['src/Uninstaller.php'] = <<<PHP
<?php
namespace {$ns};
final class Uninstaller implements \\TheNguyen\\CMS\\Contracts\\PluginUninstaller
{
    public function uninstall(\\TheNguyen\\CMS\\Support\\Plugin \$plugin, bool \$purgeData): void
    {
        \$GLOBALS['__pdu_uninstall'][] = [\$plugin->slug, \$purgeData];
        {$throw}
        if (\$purgeData) { {$drops} }
    }
}
PHP;

        return $this->writePlugin($slug, array_merge(['uninstall' => $ns.'\\Uninstaller'], $manifest), $files);
    }

    private function createTable(string $table, bool $fail = false): string
    {
        $body = $fail ? "throw new \\RuntimeException('migration exploded');" : "\\Illuminate\\Support\\Facades\\Schema::create('{$table}', function (\$t) { \$t->id(); \$t->string('v')->nullable(); });";

        return "<?php\nreturn new class extends \\Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void { {$body} }\n    public function down(): void { \\Illuminate\\Support\\Facades\\Schema::dropIfExists('{$table}'); }\n};\n";
    }

    private function activate(string $slug): \TheNguyen\CMS\Support\PluginActivationResult
    {
        $this->forgetExtensionServices();

        return app('cms.plugin_lifecycle')->activate($slug, TrustedLifecycle::actor());
    }

    private function deactivate(string $slug): bool
    {
        return app('cms.plugin_lifecycle')->deactivate($slug, TrustedLifecycle::actor());
    }

    private function uninstall(string $slug, bool $purge): PluginUninstallResult
    {
        $this->forgetExtensionServices();

        return app('cms.plugin_lifecycle')->uninstall($slug, $purge, TrustedLifecycle::actor());
    }

    private function records(string $table): int
    {
        return count(array_filter($this->allRecords(), static fn (string $m): bool => str_ends_with($m, '_create_'.$table)));
    }

    /** The plugin.delete journal rows of $slug, oldest first (after_state decoded in PHP: MySQL normalises JSON text). */
    private function journal(string $slug): \Illuminate\Support\Collection
    {
        return DB::table('cms_security_events')->where('action', 'plugin.delete')->orderBy('id')->get()
            ->filter(static fn (object $row): bool => (json_decode((string) $row->after_state, true)['target'] ?? null) === $slug)->values();
    }

    /** Records equal to $name byte for byte (SQL `=` ignores case on MySQL/MariaDB). */
    private function exact(string $name): int
    {
        return count(array_keys($this->allRecords(), $name, true));
    }

    /** @return list<string> */
    private function allRecords(): array
    {
        return DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
    }

    private function installed(string $slug, array $tables): void
    {
        $result = $this->activate($slug);
        $this->assertTrue($result->success, $result->message);
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} created on activation");
            $this->assertSame(1, $this->records($table));
        }
    }

    // ---- 1-5 install, use, deactivate, keep-data uninstall and reinstall ------------------

    public function test_keep_data_uninstall_and_reinstall_keep_data_and_records(): void
    {
        $this->purgeable('kd-notes', ['kd_notes']);
        $this->installed('kd-notes', ['kd_notes']);
        DB::table('kd_notes')->insert(['v' => 'kept']);

        $this->assertTrue($this->deactivate('kd-notes'));
        $this->installed('kd-notes', ['kd_notes']);
        $this->assertTrue($this->deactivate('kd-notes'));

        $result = $this->uninstall('kd-notes', false);
        $this->assertTrue($result->success, $result->message);
        $this->assertFalse($result->purgedData);
        $this->assertTrue(Schema::hasTable('kd_notes'));
        $this->assertSame(1, $this->records('kd_notes'), 'keep-data never forgets records');

        $this->purgeable('kd-notes', ['kd_notes']);
        $this->installed('kd-notes', ['kd_notes']); // the unguarded migration did not run again
        $this->assertSame(['kept'], DB::table('kd_notes')->pluck('v')->all());
    }

    // ---- 6-8 purge, reinstall after purge, repeated cycles ---------------------------------

    public function test_reinstall_after_purge_recreates_the_schema(): void
    {
        $this->purgeable('dd-notes', ['dd_notes']);
        $this->installed('dd-notes', ['dd_notes']);
        DB::table('dd_notes')->insert(['v' => 'old']);
        $this->assertTrue($this->deactivate('dd-notes'));

        $result = $this->uninstall('dd-notes', true);
        $this->assertTrue($result->success, $result->message);
        $this->assertTrue($result->purgedData);
        $this->assertFalse(Schema::hasTable('dd_notes'));
        $this->assertSame(0, $this->records('dd_notes'), 'the purged plugin migration record is forgotten');

        $this->purgeable('dd-notes', ['dd_notes']);
        $this->installed('dd-notes', ['dd_notes']);
        $this->assertSame(0, DB::table('dd_notes')->count(), 'starts empty');
    }

    public function test_repeated_purge_and_reinstall_cycles(): void
    {
        for ($cycle = 1; $cycle <= 3; $cycle++) {
            $this->purgeable('cy-notes', ['cy_notes', 'cy_tags']);
            $this->installed('cy-notes', ['cy_notes', 'cy_tags']);
            $this->assertTrue($this->deactivate('cy-notes'));
            $this->assertTrue($this->uninstall('cy-notes', true)->success, "cycle {$cycle}");
            $this->assertSame(0, $this->records('cy_notes') + $this->records('cy_tags'));
            $this->assertFalse(Schema::hasTable('cy_notes') || Schema::hasTable('cy_tags'));
        }
    }

    // ---- 9, 18 other plugins and Core keep their records ----------------------------------

    public function test_purge_touches_only_the_purged_plugins_records(): void
    {
        $this->purgeable('mp-a', ['mp_a_rows']);
        $this->purgeable('mp-b', ['mp_b_rows']);
        $this->installed('mp-a', ['mp_a_rows']);
        $this->installed('mp-b', ['mp_b_rows']);
        $this->assertTrue($this->deactivate('mp-a'));
        $before = $this->allRecords();

        $this->assertTrue($this->uninstall('mp-a', true)->success);

        $this->assertSame(array_values(array_diff($before, ['2026_12_12_000001_create_mp_a_rows'])), $this->allRecords(), 'exactly one record removed: Core and mp-b records unchanged');
        $this->assertTrue(Schema::hasTable('mp_b_rows'));
        $this->assertTrue(Schema::hasTable('users'), 'Core tables untouched');
    }

    // ---- 10 migration-name collisions -------------------------------------------------------

    public function test_a_migration_name_shipped_by_another_plugin_is_kept(): void
    {
        // Same file name in two plugins: the repository cannot tell whose record it is.
        $this->purgeable('cl-a', ['cl_shared']);
        $this->purgeable('cl-b', ['cl_shared']);
        $this->installed('cl-a', ['cl_shared']);
        $this->assertTrue($this->deactivate('cl-a'));

        $result = $this->uninstall('cl-a', true);

        $this->assertTrue($result->success, $result->message);
        $this->assertSame(1, $this->records('cl_shared'), 'shared name kept');
        $this->assertStringContainsString('2026_12_12_000001_create_cl_shared', implode(' ', $result->warnings));
    }

    public function test_a_migration_name_shipped_by_core_is_kept(): void
    {
        $core = DB::table('migrations')->orderBy('id')->value('migration');
        $this->assertNotNull($core);
        $this->purgeable('cl-core', ['cl_core_rows'], ['database/migrations/'.$core.'.php' => $this->createTable('cl_never')]);
        $this->installed('cl-core', ['cl_core_rows']);
        $this->assertFalse(Schema::hasTable('cl_never'), 'Laravel treats the Core name as already run');
        $this->assertTrue($this->deactivate('cl-core'));

        $result = $this->uninstall('cl-core', true);

        $this->assertTrue($result->success, $result->message);
        $this->assertSame(1, $this->exact($core), 'Core record kept');
        $this->assertSame(0, $this->records('cl_core_rows'));
    }

    public function test_a_case_variant_of_a_core_migration_name_is_kept(): void
    {
        // MySQL/MariaDB compare `migration` without case: deleting the variant would also delete Core's row.
        $core = DB::table('migrations')->orderBy('id')->value('migration');
        $variant = strtoupper($core);
        $this->assertNotSame($core, $variant);
        $this->purgeable('cv-core', ['cv_core_rows'], ['database/migrations/'.$variant.'.php' => $this->createTable('cv_variant')]);
        $this->installed('cv-core', ['cv_core_rows']);
        $this->assertSame(1, $this->exact($variant), 'the variant ran (Laravel compares names with case)');
        $this->assertTrue($this->deactivate('cv-core'));

        $result = $this->uninstall('cv-core', true);

        $this->assertTrue($result->success, $result->message);
        $this->assertSame(1, $this->exact($variant), 'variant kept');
        $this->assertSame(1, $this->exact($core), 'Core record kept');
        $this->assertStringContainsString($variant, implode(' ', $result->warnings));
        $this->assertSame(0, $this->records('cv_core_rows'), 'the plugin\'s own distinct name is still forgotten');
    }

    // ---- 11 dependencies ---------------------------------------------------------------------

    public function test_purge_refused_by_an_active_dependent_changes_nothing(): void
    {
        $this->purgeable('dp-base', ['dp_base_rows']);
        $this->writePlugin('dp-child', ['requires' => ['plugins' => ['dp-base' => '*']]]);
        $this->installed('dp-base', ['dp_base_rows']);
        $this->assertTrue($this->activate('dp-child')->success);
        $before = $this->allRecords();

        $result = $this->uninstall('dp-base', true);

        $this->assertFalse($result->success);
        $this->assertSame($before, $this->allRecords());
        $this->assertTrue(Schema::hasTable('dp_base_rows'));
        $this->assertSame([], $GLOBALS['__pdu_uninstall']);
    }

    // ---- 12 shared structures: Core deletes no table or data, only the plugin's own records ----

    public function test_core_removes_records_only_never_tables(): void
    {
        // The purge drops only one of the two tables its migrations created.
        $this->purgeable('sh-notes', ['sh_notes']);
        File::put($this->pluginsRoot.'/sh-notes/database/migrations/2026_12_12_000002_create_sh_kept.php', $this->createTable('sh_kept'));
        $this->installed('sh-notes', ['sh_notes', 'sh_kept']);
        DB::table('sh_kept')->insert(['v' => 'mine']);
        $this->assertTrue($this->deactivate('sh-notes'));

        $this->assertTrue($this->uninstall('sh-notes', true)->success);

        $this->assertTrue(Schema::hasTable('sh_kept'), 'Core dropped nothing');
        $this->assertSame(['mine'], DB::table('sh_kept')->pluck('v')->all());

        // The plugin left a table behind: reinstall is refused cleanly, never half-active.
        $this->purgeable('sh-notes', ['sh_notes']);
        File::put($this->pluginsRoot.'/sh-notes/database/migrations/2026_12_12_000002_create_sh_kept.php', $this->createTable('sh_kept'));
        $result = $this->activate('sh-notes');
        $this->assertFalse($result->success);
        $this->assertNotContains('sh-notes', (array) settings('extensions.active_plugins', []));
    }

    // ---- 13 partial migration failure -------------------------------------------------------

    public function test_purge_after_a_partial_migration_failure_allows_a_clean_reinstall(): void
    {
        // Same file both times (the migrator caches required migration files per process): it fails while the flag is set.
        $flaky = ['database/migrations/2026_12_12_000009_create_pf_two.php' => str_replace('{ \\Illuminate', "{ if (! empty(\$GLOBALS['__pdu_fail'])) { throw new \\RuntimeException('migration exploded'); } \\Illuminate", $this->createTable('pf_two'))];
        $GLOBALS['__pdu_fail'] = true;
        $this->purgeable('pf-notes', ['pf_one'], $flaky);
        $this->assertFalse($this->activate('pf-notes')->success);
        $this->assertSame(1, $this->records('pf_one'));
        $this->assertSame(0, $this->records('pf_two'));

        $this->assertTrue($this->uninstall('pf-notes', true)->success);
        $this->assertSame(0, $this->records('pf_one'));

        unset($GLOBALS['__pdu_fail']);
        $this->purgeable('pf-notes', ['pf_one'], $flaky);
        $this->installed('pf-notes', ['pf_one', 'pf_two']);
    }

    // ---- 14, 19 partial purge failure and recovery --------------------------------------

    public function test_a_failed_purge_keeps_records_and_files_and_a_retry_completes(): void
    {
        $dir = $this->purgeable('rf-notes', ['rf_notes'], purgeThrows: true);
        $this->installed('rf-notes', ['rf_notes']);
        $this->assertTrue($this->deactivate('rf-notes'));

        // Fault Isolation §3.2: the failing uninstaller taints this process (after journaling); the
        // retry below runs as a new process.
        try {
            $this->uninstall('rf-notes', true);
            $this->fail('A failing uninstaller must taint the process.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed) {
        }
        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::resetForTesting();
        $this->assertDirectoryExists($dir);
        $this->assertSame(1, $this->records('rf_notes'), 'records kept while the data cleanup did not finish');

        $GLOBALS['__pdu_allow'] = true;
        try {
            $this->assertTrue($this->uninstall('rf-notes', true)->success);
        } finally {
            unset($GLOBALS['__pdu_allow']);
        }
        $this->assertSame(0, $this->records('rf_notes'));
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_a_failure_to_clear_records_keeps_the_files_and_a_retry_completes(): void
    {
        $dir = $this->purgeable('fr-notes', ['fr_notes']);
        $this->installed('fr-notes', ['fr_notes']);
        $this->assertTrue($this->deactivate('fr-notes'));
        $this->app->instance('cms.plugin_database', new class(app('migrator')) extends \TheNguyen\CMS\Services\PluginDatabaseManager
        {
            public function forgetPurgedMigrations(\TheNguyen\CMS\Support\Plugin $plugin, array $others): array
            {
                throw new \RuntimeException('database went away');
            }
        });

        $failed = $this->uninstall('fr-notes', true);

        $this->assertFalse($failed->success);
        $this->assertTrue($failed->purgedData, 'the data cleanup ran');
        $this->assertDirectoryExists($dir);
        $this->assertFalse(Schema::hasTable('fr_notes'));
        $this->assertSame(1, $this->records('fr_notes'));
        $outcome = $this->journal('fr-notes')->last();
        $this->assertSame('failed', $outcome->outcome);
        $this->assertSame('partial', $outcome->reason_code);

        // Retry: the plugin's uninstaller runs again (it must be idempotent), then the records are cleared.
        $this->app->forgetInstance('cms.plugin_database');
        $this->assertTrue($this->uninstall('fr-notes', true)->success);
        $this->assertSame([['fr-notes', true], ['fr-notes', true]], $GLOBALS['__pdu_uninstall']);
        $this->assertSame(0, $this->records('fr_notes'));
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_records_are_forgotten_even_when_the_files_cannot_be_removed(): void
    {
        $dir = $this->purgeable('rm-notes', ['rm_notes']);
        $this->installed('rm-notes', ['rm_notes']);
        $this->assertTrue($this->deactivate('rm-notes'));
        File::swap(new class extends \Illuminate\Filesystem\Filesystem
        {
            public function deleteDirectory($directory, $preserve = false)
            {
                return false;
            }
        });

        try {
            $result = $this->uninstall('rm-notes', true);
        } finally {
            File::swap(new \Illuminate\Filesystem\Filesystem);
        }

        $this->assertFalse($result->success);
        $this->assertTrue($result->purgedData);
        $this->assertDirectoryExists($dir);
        $this->assertSame(0, $this->records('rm_notes'), 'data and records agree: both gone');
        $this->installed('rm-notes', ['rm_notes']); // the still-installed plugin can be activated again
    }

    // ---- 15 concurrency ------------------------------------------------------------------------

    public function test_purge_is_refused_while_another_migration_runs(): void
    {
        $this->purgeable('cc-notes', ['cc_notes']);
        $this->installed('cc-notes', ['cc_notes']);
        $this->assertTrue($this->deactivate('cc-notes'));
        $handle = fopen(storage_path('app/tncms-installer-locks/migrations.lock'), 'c');
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $result = $this->uninstall('cc-notes', true);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertFalse($result->success);
        $this->assertSame([], $GLOBALS['__pdu_uninstall'], 'refused before the data cleanup');
        $this->assertTrue(Schema::hasTable('cc_notes'));
        $this->assertSame(1, $this->records('cc_notes'));
    }

    // ---- 16 authorization -----------------------------------------------------------------------

    public function test_an_unauthorized_purge_changes_nothing(): void
    {
        $this->purgeable('au-notes', ['au_notes']);
        $this->installed('au-notes', ['au_notes']);
        $this->assertTrue($this->deactivate('au-notes'));

        try {
            app('cms.plugin_lifecycle')->uninstall('au-notes', true, null);
            $this->fail('an actor is required');
        } catch (SecurityInvariantViolation) {
        }

        $this->assertTrue(Schema::hasTable('au_notes'));
        $this->assertSame(1, $this->records('au_notes'));
        $this->assertSame([], $GLOBALS['__pdu_uninstall']);
    }

    // ---- 17 audit ----------------------------------------------------------------------------------

    public function test_the_purge_is_journaled(): void
    {
        $this->purgeable('ad-notes', ['ad_notes']);
        $this->installed('ad-notes', ['ad_notes']);
        $this->assertTrue($this->deactivate('ad-notes'));

        $this->assertTrue($this->uninstall('ad-notes', true)->success);

        $rows = $this->journal('ad-notes');
        $this->assertCount(2, $rows, 'started + outcome');
        $this->assertSame('succeeded', $rows->last()->outcome);
        $after = json_decode((string) $rows->last()->after_state, true);
        $this->assertTrue($after['purged']);
        // assertEquals: MySQL stores JSON objects with their keys reordered.
        $this->assertEquals(['forgotten' => 1, 'kept' => 0, 'kept_names' => [], 'forgotten_names' => ['2026_12_12_000001_create_ad_notes'], 'names_complete' => true], $after['migration_records'], 'the forgotten records are audited');
    }

    public function test_a_kept_record_is_audited(): void
    {
        $core = DB::table('migrations')->orderBy('id')->value('migration');
        $this->purgeable('ak-core', ['ak_rows'], ['database/migrations/'.$core.'.php' => $this->createTable('ak_never')]);
        $this->installed('ak-core', ['ak_rows']);
        $this->assertTrue($this->deactivate('ak-core'));

        $this->assertTrue($this->uninstall('ak-core', true)->success);

        $records = json_decode((string) $this->journal('ak-core')->last()->after_state, true)['migration_records'];
        $this->assertSame(1, $records['kept']);
        $this->assertSame([$core], $records['kept_names']);
        $this->assertSame(['2026_12_12_000001_create_ak_rows'], $records['forgotten_names']);
    }

    public function test_a_large_purge_keeps_its_journal_target_and_counts(): void
    {
        $extra = [];
        for ($i = 0; $i < 60; $i++) {
            $extra[sprintf('database/migrations/2026_12_12_1%05d_create_lg_table_with_a_rather_long_descriptive_name_%02d.php', $i, $i)] = "<?php
return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void {} public function down(): void {} };
";
        }
        $this->purgeable('lg-notes', ['lg_notes'], $extra);
        $this->installed('lg-notes', ['lg_notes']);
        $this->assertTrue($this->deactivate('lg-notes'));

        $this->assertTrue($this->uninstall('lg-notes', true)->success);

        $rows = $this->journal('lg-notes');
        $this->assertCount(2, $rows, 'the outcome row still names its target');
        $records = json_decode((string) $rows->last()->after_state, true)['migration_records'];
        $this->assertSame(61, $records['forgotten']);
        $this->assertFalse($records['names_complete']);
        $this->assertNotEmpty($records['forgotten_names']);
        $this->assertSame([], array_values(array_filter($this->allRecords(), static fn (string $m): bool => str_contains($m, '_create_lg_'))), 'all 61 forgotten');
    }

    public function test_a_large_purge_of_non_ascii_names_keeps_its_journal_target(): void
    {
        // The audit encodes é as é (6 bytes): the name budget must count encoded bytes, not UTF-8 bytes.
        $extra = [];
        for ($i = 0; $i < 40; $i++) {
            $extra[sprintf('database/migrations/2026_12_12_2%05d_créé_éé_ééééé_éééé_éé_ééééééé_%02d.php', $i, $i)] = "<?php\nreturn new class extends \Illuminate\Database\Migrations\Migration { public function up(): void {} public function down(): void {} };\n";
        }
        $this->purgeable('na-notes', ['na_notes'], $extra);
        $this->installed('na-notes', ['na_notes']);
        $this->assertTrue($this->deactivate('na-notes'));

        $this->assertTrue($this->uninstall('na-notes', true)->success);

        $after = json_decode((string) $this->journal('na-notes')->last()->after_state, true);
        $this->assertSame('na-notes', $after['target'], 'the outcome row was not truncated');
        $this->assertSame(41, $after['migration_records']['forgotten']);
        $this->assertFalse($after['migration_records']['names_complete']);
    }

    // ---- the database decides equality ------------------------------------------------------------

    public function test_an_accent_variant_of_a_core_migration_name_is_never_deleted_with_it(): void
    {
        $core = DB::table('migrations')->orderBy('id')->value('migration');
        $variant = preg_replace('/e/', 'é', $core, 1);
        $this->assertNotSame($core, $variant);
        $this->assertCollationVariantIsSafe('av-core', $core, $variant);
    }

    public function test_a_trailing_space_variant_of_a_core_migration_name_is_never_deleted_with_it(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows strips a trailing space from file names.');
        }
        $core = DB::table('migrations')->orderBy('id')->value('migration');
        $this->assertCollationVariantIsSafe('ts-core', $core, $core.' ');
    }

    private function assertCollationVariantIsSafe(string $slug, string $core, string $variant): void
    {
        $table = str_replace('-', '_', $slug).'_rows';
        $this->purgeable($slug, [$table], ['database/migrations/'.$variant.'.php' => $this->createTable($slug === 'av-core' ? 'av_variant' : 'ts_variant')]);
        $this->installed($slug, [$table]);
        $this->assertSame(1, $this->exact($variant), 'the variant ran (Laravel compares names byte for byte)');
        // What this engine's collation considers equal to the variant: SQLite none, MySQL/MariaDB also Core's row.
        $ambiguous = DB::table('migrations')->where('migration', $variant)->count() > 1;
        $this->assertTrue($this->deactivate($slug));

        $result = $this->uninstall($slug, true);

        $this->assertTrue($result->success, $result->message);
        $this->assertSame(1, $this->exact($core), 'Core record kept on every engine');
        $this->assertSame($ambiguous ? 1 : 0, $this->exact($variant), $ambiguous ? 'ambiguous for this collation: kept' : 'distinct for this collation: forgotten');
        if ($ambiguous) {
            $this->assertStringContainsString($variant, implode(' ', $result->warnings));
        }
        $this->assertSame(0, $this->records($table), 'the own distinct name is still forgotten');
    }
}
