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
use TheNguyen\CMS\Security\SerializationUnavailableException;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;

/**
 * Extension state is changed on the committed
 * value under the extension-state lock, lifecycle operations on one extension never overlap,
 * and the journal reports `recovered` only for an interrupted operation. The cross-process
 * races themselves are proven by the independent-process probe.
 */
final class LifecycleSerializationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function root(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-r1-lifecycle-'.getmypid();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        File::deleteDirectory($this->root());
        config(['cms.paths.plugins' => $this->root()]);

        foreach (['ra', 'rb', 'rc'] as $slug) {
            File::ensureDirectoryExists($this->root().'/'.$slug);
            File::put($this->root().'/'.$slug.'/plugin.json', (string) json_encode(['name' => 'R1 '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'R1']));
        }

        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root());
        parent::tearDown();
    }

    private function actor(): LifecycleActor
    {
        return LifecycleActor::system(SystemContext::console('r1-test'));
    }

    /** @return list<string> */
    private function committedActive(): array
    {
        return (array) json_decode((string) DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->value('value'), true);
    }

    /** @return list<string> "action outcome[/reason]" for $target */
    private function journal(string $target): array
    {
        return DB::table('cms_security_events')->where('target_type', 'extension')->orderBy('id')->get()
            ->filter(fn ($r): bool => (json_decode((string) $r->after_state, true)['target'] ?? null) === $target)
            ->map(fn ($r): string => $r->action.' '.$r->outcome.($r->reason_code ? '/'.$r->reason_code : ''))
            ->values()->all();
    }

    public function test_an_activation_merges_into_the_committed_list_not_a_stale_cached_one(): void
    {
        $lifecycle = app('cms.plugin_lifecycle');
        $this->assertTrue($lifecycle->activate('ra', $this->actor())->success);
        settings()->get('extensions.active_plugins'); // this request has now cached ["ra"]

        // Another process commits a different list meanwhile (no cache clear reaches this one).
        DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->update(['value' => json_encode(['ra', 'rb'])]);

        $this->assertTrue($lifecycle->activate('rc', $this->actor())->success);
        $this->assertSame(['ra', 'rb', 'rc'], $this->committedActive());

        $this->assertTrue($lifecycle->deactivate('ra', $this->actor()));
        $this->assertSame(['rb', 'rc'], $this->committedActive());
    }

    public function test_a_deactivation_already_performed_elsewhere_is_reported_as_no_change(): void
    {
        $lifecycle = app('cms.plugin_lifecycle');
        $lifecycle->activate('ra', $this->actor());
        settings()->get('extensions.active_plugins');
        DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->update(['value' => json_encode([])]);

        $this->assertFalse($lifecycle->deactivate('ra', $this->actor()));
        $this->assertSame(['plugin.deactivate started', 'plugin.deactivate failed/no_change'], array_slice($this->journal('ra'), -2));
    }

    public function test_lifecycle_operations_are_refused_while_the_extension_is_locked(): void
    {
        $lifecycle = app('cms.plugin_lifecycle');
        $lifecycle->activate('rb', $this->actor());

        ExtensionInstallTransaction::exclusively($this->root(), ['ra'], function () use ($lifecycle): void {
            $this->assertFalse($lifecycle->activate('ra', $this->actor())->success);
            $this->assertFalse(app('cms.extension_installer')->deletePlugin('ra', actor: $this->actor())->success);
        });
        ExtensionInstallTransaction::exclusively($this->root(), ['rb'], function () use ($lifecycle): void {
            $this->assertFalse($lifecycle->deactivate('rb', $this->actor()));
        });

        $this->assertSame(['rb'], $this->committedActive());
        $this->assertDirectoryExists($this->root().'/ra');
        // A refusal is one terminal row (stage busy), never a `started` row.
        $this->assertSame(['plugin.activate failed/no_change', 'plugin.delete failed/no_change'], $this->journal('ra'));
        $this->assertSame('plugin.deactivate failed/no_change', $this->journal('rb')[2] ?? null);

        // Released: the same operations proceed.
        $this->assertTrue($lifecycle->activate('ra', $this->actor())->success);
    }

    public function test_the_lock_is_released_after_a_failing_operation(): void
    {
        try {
            ExtensionInstallTransaction::exclusively($this->root(), ['ra'], fn () => throw new \RuntimeException('operation failed'));
        } catch (\RuntimeException) {
        }

        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ra', $this->actor())->success);
    }

    public function test_an_interrupted_operation_is_recovered_but_a_completed_one_is_not(): void
    {
        // An operation that recorded `started` and never finished (crashed process).
        app(\TheNguyen\CMS\Security\LifecycleJournal::class)->begin($this->actor(), 'plugin.activate', 'ra');
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ra', $this->actor())->success);
        $this->assertSame('plugin.activate succeeded/recovered', $this->journal('ra')[2]);

        // A normal sequence afterwards is not recovery.
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate('ra', $this->actor()));
        $rows = $this->journal('ra');
        $this->assertSame('plugin.deactivate succeeded', end($rows));
    }

    public function test_a_busy_refusal_does_not_hide_an_interrupted_operation(): void
    {
        app(\TheNguyen\CMS\Security\LifecycleJournal::class)->begin($this->actor(), 'plugin.activate', 'ra'); // crashed

        ExtensionInstallTransaction::exclusively($this->root(), ['ra'], function (): void {
            $this->assertFalse(app('cms.plugin_lifecycle')->activate('ra', $this->actor())->success);
        });

        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ra', $this->actor())->success);
        $rows = $this->journal('ra');
        $this->assertSame('plugin.activate succeeded/recovered', end($rows));
    }

    public function test_a_theme_deactivation_is_refused_while_the_active_theme_is_locked(): void
    {
        $current = (string) app('cms.theme')->active()?->slug;
        $this->assertNotSame('', $current);

        ExtensionInstallTransaction::exclusively((string) config('cms.paths.themes', base_path('themes')), [$current], function (): void {
            $this->assertFalse(app('cms.theme')->deactivate($this->actor()));
        });

        $this->assertSame($current, app('cms.theme')->active()?->slug);
        $rows = $this->journal($current);
        $this->assertSame('theme.deactivate failed/no_change', end($rows));
    }

    public function test_recovery_restores_the_extension_state_lock(): void
    {
        DB::table('cms_security_locks')->where('name', SerializedTransaction::EXTENSION_STATE)->delete();

        $this->artisan('cms:security:recover')->assertSuccessful();

        $this->assertTrue(DB::table('cms_security_locks')->where('name', SerializedTransaction::EXTENSION_STATE)->exists());
        $this->assertTrue(app('cms.plugin_lifecycle')->activate('ra', $this->actor())->success);
    }

    public function test_a_missing_extension_state_lock_refuses_the_state_change(): void
    {
        DB::table('cms_security_locks')->where('name', SerializedTransaction::EXTENSION_STATE)->delete();

        $this->expectException(SerializationUnavailableException::class);

        try {
            app('cms.extension')->activatePlugin('ra', $this->actor());
        } finally {
            $this->assertSame([], $this->committedActive());
        }
    }
}
