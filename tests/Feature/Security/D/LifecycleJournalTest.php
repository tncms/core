<?php

declare(strict_types=1);

namespace Tests\Feature\Security\D;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\LifecycleJournal;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Extension lifecycle operations are
 * journaled truthfully: `started` before any change, then exactly one terminal
 * row that says what really happened, correlated by an operation id.
 */
final class LifecycleJournalTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const SLUG = 'journal-probe';

    private ?string $failInsertWhen = null;

    private function root(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-d-journal-'.getmypid();
        File::ensureDirectoryExists($root);

        return $root;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root()]);
        app('cms.extension')->flushRegistry();

        DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
            if ($this->failInsertWhen !== null && str_contains(str_replace(['`', '"'], '', $query), 'insert into cms_security_events') && in_array($this->failInsertWhen, $bindings, true)) {
                throw new \RuntimeException('simulated audit store failure');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->failInsertWhen = null;
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function writePlugin(string $slug = self::SLUG, bool $failingMigration = false): void
    {
        $dir = $this->root().DIRECTORY_SEPARATOR.$slug;
        File::ensureDirectoryExists($dir.'/database/migrations');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'Journal '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'D Tests'], JSON_PRETTY_PRINT));

        if ($failingMigration) {
            File::put($dir.'/database/migrations/2026_12_03_000001_journal_probe_fail.php', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        throw new \\RuntimeException('probe migration failure');\n    }\n};\n");
        }

        app('cms.extension')->flushRegistry();
    }

    private function superAdmin(): LifecycleActor
    {
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);

        return LifecycleActor::user($sa);
    }

    /** @return list<array{action: string, outcome: string, reason: ?string, op: ?string, state: array<string, mixed>}> */
    private function journal(): array
    {
        return DB::table('cms_security_events')
            ->where('target_type', 'extension')
            ->orderBy('id')
            ->get()
            ->map(function ($row): array {
                $state = json_decode((string) $row->after_state, true) ?: [];

                return ['action' => $row->action, 'outcome' => $row->outcome, 'reason' => $row->reason_code, 'op' => $state['operation_id'] ?? null, 'state' => $state];
            })
            ->all();
    }

    /** @return list<string> "action outcome[/reason]" */
    private function summary(): array
    {
        return array_map(static fn (array $r): string => $r['action'].' '.$r['outcome'].($r['reason'] !== null ? '/'.$r['reason'] : ''), $this->journal());
    }

    public function test_successful_activation_and_deactivation_are_journaled_with_one_operation_id_each(): void
    {
        $this->writePlugin();
        $actor = $this->superAdmin();

        $this->assertTrue(app('cms.plugin_lifecycle')->activate(self::SLUG, $actor)->success);
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate(self::SLUG, $actor));

        $this->assertSame([
            'plugin.activate started',
            'plugin.activate succeeded',
            'plugin.deactivate started',
            'plugin.deactivate succeeded',
        ], $this->summary());

        $rows = $this->journal();
        $this->assertSame($rows[0]['op'], $rows[1]['op']);
        $this->assertSame($rows[2]['op'], $rows[3]['op']);
        $this->assertNotSame($rows[0]['op'], $rows[2]['op']);
        $this->assertSame(self::SLUG, $rows[1]['state']['target']);
    }

    public function test_a_denied_operation_writes_a_denial_and_never_a_started_row(): void
    {
        $this->writePlugin();
        $admin = $this->userWithRole('admin');
        $this->reauth($admin);

        try {
            app('cms.plugin_lifecycle')->activate(self::SLUG, LifecycleActor::user($admin));
            $this->fail('expected a refusal');
        } catch (SecurityInvariantViolation) {
        }

        $this->assertSame(['plugin.activate denied/not_super_admin'], $this->summary(), 'a denial only: nothing started');
        $this->assertFalse(app('cms.extension')->isPluginActive(self::SLUG));
    }

    public function test_a_precondition_failure_is_failed_with_no_change(): void
    {
        $actor = $this->superAdmin();

        $this->assertFalse(app('cms.plugin_lifecycle')->activate('not-installed', $actor)->success);

        $this->assertSame(['plugin.activate started', 'plugin.activate failed/no_change'], $this->summary());
    }

    public function test_a_failed_migration_is_journaled_as_partial_and_the_plugin_stays_inactive(): void
    {
        $this->writePlugin(failingMigration: true);

        $result = app('cms.plugin_lifecycle')->activate(self::SLUG, $this->superAdmin());

        $this->assertFalse($result->success);
        $this->assertFalse(app('cms.extension')->isPluginActive(self::SLUG));
        $this->assertSame(['plugin.activate started', 'plugin.activate failed/partial'], $this->summary());
        $this->assertSame('install', $this->journal()[1]['state']['stage']);
    }

    public function test_when_started_cannot_be_audited_nothing_changes(): void
    {
        $this->writePlugin();
        $this->failInsertWhen = 'started';

        $result = app('cms.plugin_lifecycle')->activate(self::SLUG, $this->superAdmin());

        $this->failInsertWhen = null;
        $this->assertFalse($result->success);
        $this->assertFalse(app('cms.extension')->isPluginActive(self::SLUG));
        $this->assertSame([], $this->summary());
    }

    public function test_a_missing_audit_table_refuses_the_operation_instead_of_escaping(): void
    {
        $this->writePlugin();
        $actor = $this->superAdmin();
        \Illuminate\Support\Facades\Schema::drop('cms_security_events');

        $result = app('cms.plugin_lifecycle')->activate(self::SLUG, $actor);

        $this->assertFalse($result->success);
        $this->assertFalse(app('cms.extension')->isPluginActive(self::SLUG));
    }

    public function test_an_operation_whose_outcome_cannot_be_audited_is_not_reported_as_success_and_stays_incomplete(): void
    {
        $this->writePlugin();
        $actor = $this->superAdmin();
        $this->failInsertWhen = 'succeeded';

        $result = app('cms.plugin_lifecycle')->activate(self::SLUG, $actor);

        $this->failInsertWhen = null;
        $this->assertFalse($result->success, 'never silent success');
        $this->assertStringContainsString('could not record', (string) $result->error);
        $this->assertTrue(app('cms.extension')->isPluginActive(self::SLUG), 'the filesystem/state change really happened');
        $this->assertSame(['plugin.activate started'], $this->summary());

        $incomplete = app(LifecycleJournal::class)->incomplete();
        $this->assertCount(1, $incomplete);
        $this->assertSame(self::SLUG, $incomplete[0]['target']);

        Artisan::call('cms:security:events', ['--incomplete' => true]);
        $this->assertStringContainsString(self::SLUG, Artisan::output());

        // The next operation on the target records that it resolved the unresolved one.
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate(self::SLUG, $actor));
        $this->assertSame(['plugin.activate started', 'plugin.deactivate started', 'plugin.deactivate succeeded/recovered'], $this->summary());
    }

    public function test_theme_activation_failing_after_asset_publication_is_partial_not_no_change(): void
    {
        $actor = $this->superAdmin();
        \TheNguyen\CMS\Models\Setting::saving(static function ($setting): void {
            if ($setting->group === 'theme' && $setting->key === 'active') {
                throw new \RuntimeException('settings store unavailable');
            }
        });

        $this->assertFalse(app('cms.theme')->activate('default', $actor));

        $this->assertSame(['theme.activate started', 'theme.activate failed/partial'], $this->summary());
        $last = $this->journal()[1]['state'];
        $this->assertSame('switch', $last['stage']);
        $this->assertSame(['default'], $last['published']);
    }

    public function test_install_and_delete_are_journaled(): void
    {
        $actor = $this->superAdmin();
        $zip = $this->root().DIRECTORY_SEPARATOR.'journal-zip.zip';
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString('journal-zip/plugin.json', (string) json_encode(['name' => 'Zip', 'slug' => 'journal-zip', 'version' => '1.0.0', 'author' => 'D Tests']));
        $archive->close();

        $this->assertTrue(app('cms.extension_installer')->installPluginFromZip($zip, false, $actor)->success);
        $this->assertFalse(app('cms.extension_installer')->installPluginFromZip($zip, false, $actor)->success, 'exists, not overwriting');
        $this->assertTrue(app('cms.extension_installer')->deletePlugin('journal-zip', $actor)->success);
        $this->assertFalse(app('cms.extension_installer')->deletePlugin('journal-zip', $actor)->success, 'already gone');

        $this->assertSame([
            'plugin.install started', 'plugin.install succeeded',
            'plugin.install started', 'plugin.install failed/no_change',
            'plugin.delete started', 'plugin.delete succeeded',
            'plugin.delete started', 'plugin.delete failed/no_change',
        ], $this->summary());
        $this->assertSame('journal-zip.zip', $this->journal()[1]['state']['target']);
        $this->assertSame('journal-zip', $this->journal()[1]['state']['slug']);
    }

    public function test_journal_rows_survive_a_rolled_back_caller_transaction(): void
    {
        $actor = $this->superAdmin();
        $zip = $this->root().DIRECTORY_SEPARATOR.'journal-txn.zip';
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString('journal-txn/plugin.json', (string) json_encode(['name' => 'Txn', 'slug' => 'journal-txn', 'version' => '1.0.0', 'author' => 'D Tests']));
        $archive->close();

        try {
            DB::transaction(function () use ($zip, $actor): void {
                $this->assertTrue(app('cms.extension_installer')->installPluginFromZip($zip, false, $actor)->success);

                throw new \RuntimeException('the caller rolls back its own work');
            });
        } catch (\RuntimeException) {
        }

        $this->assertDirectoryExists($this->root().DIRECTORY_SEPARATOR.'journal-txn', 'files are not transactional');
        $this->assertSame(['plugin.install started', 'plugin.install succeeded'], $this->summary());
    }

    public function test_a_same_slug_operation_of_another_family_is_not_a_recovery(): void
    {
        $actor = $this->superAdmin();
        $journal = app(LifecycleJournal::class);
        $orphan = $journal->begin($actor, 'theme.activate', 'shared-slug');

        // A plugin sharing the slug is not a "recovery" of the unresolved theme operation.
        $plugin = $journal->begin($actor, 'plugin.activate', 'shared-slug');
        $journal->finish($actor, 'plugin.activate', 'shared-slug', $plugin, true);
        $this->assertNull(DB::table('cms_security_events')->orderByDesc('id')->value('reason_code'));
    }

    public function test_incomplete_operations_are_found_beyond_any_recent_window(): void
    {
        $actor = $this->superAdmin();
        $journal = app(LifecycleJournal::class);
        $orphan = $journal->begin($actor, 'theme.activate', 'shared-slug');

        // More completed operations than any fixed recent window (the old window was 800 rows).
        for ($i = 0; $i < 410; $i++) {
            $id = $journal->begin($actor, 'plugin.activate', 'other-'.$i);
            $journal->finish($actor, 'plugin.activate', 'other-'.$i, $id, true);
        }

        $this->assertSame([$orphan], array_column($journal->incomplete(), 'operation_id'));
    }

    public function test_the_deactivate_command_does_not_report_an_unaudited_outcome_as_success(): void
    {
        $this->writePlugin();
        $this->assertTrue(app('cms.plugin_lifecycle')->activate(self::SLUG, $this->superAdmin())->success);
        $this->failInsertWhen = 'succeeded';

        $exit = Artisan::call('plugin:deactivate', ['slug' => self::SLUG]);

        $this->failInsertWhen = null;
        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('deactivated. Clear caches', Artisan::output());
    }

    public function test_journal_rows_carry_no_secrets(): void
    {
        $this->writePlugin();
        $sa = $this->userWithRole('super-admin');
        $this->reauth($sa);
        $this->assertNotSame('', (string) session()->getId());
        app('cms.plugin_lifecycle')->activate(self::SLUG, LifecycleActor::user($sa));

        $raw = DB::table('cms_security_events')->get()->map(fn ($r) => json_encode($r))->implode("\n");

        $this->assertStringNotContainsString((string) User::query()->find($sa->id)->password, $raw);
        $this->assertStringNotContainsString((string) session()->getId(), $raw);
        $this->assertStringNotContainsString((string) config('app.key'), $raw);
        $this->assertStringNotContainsString((string) $sa->email, $raw);
    }
}
