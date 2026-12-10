<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The request memo never makes a write invisible,
 * never mixes locales, and is dropped at every lifecycle boundary.
 */
final class SettingsMemoInvalidationTest extends TestCase
{
    use RefreshDatabase;

    // ---- set() / forget() (§9, §10) ---------------------------------------------------------------

    public function test_set_after_a_negative_memo_is_visible(): void
    {
        foreach (['autoload' => true, 'lazy' => false] as $case => $autoload) {
            $key = "inv.$case-new";
            $this->assertSame('dflt', settings($key, 'dflt'), $case);
            $this->assertFalse(settings()->has($key), $case);
            settings()->set($key, 'A', 'string', ['autoload' => $autoload]);
            $this->assertSame('A', settings($key), $case);
            $this->assertTrue(settings()->has($key), $case);
        }
    }

    public function test_set_after_a_hit_is_visible(): void
    {
        foreach (['autoload' => true, 'lazy' => false] as $case => $autoload) {
            $key = "inv.$case-hit";
            settings()->set($key, 'A', 'string', ['autoload' => $autoload]);
            $this->assertSame('A', settings($key), $case);
            settings()->set($key, 'B', 'string', ['autoload' => $autoload]);
            $this->assertSame('B', settings($key), $case);
        }
    }

    public function test_moving_a_key_between_autoload_and_lazy_is_visible(): void
    {
        settings()->set('inv.move', 'A', 'string', ['autoload' => true]);
        $this->assertSame('A', settings('inv.move'));
        settings()->set('inv.move', 'B', 'string', ['autoload' => false]);
        $this->assertSame('B', settings('inv.move'));
    }

    public function test_forget_invalidates_the_hit(): void
    {
        foreach (['autoload' => true, 'lazy' => false] as $case => $autoload) {
            $key = "inv.$case-gone";
            settings()->set($key, 'A', 'string', ['autoload' => $autoload]);
            $this->assertSame('A', settings($key), $case);
            settings()->forget($key);
            $this->assertSame('dflt', settings($key, 'dflt'), $case);
            $this->assertFalse(settings()->has($key), $case);
        }
    }

    // ---- clearCache() / refresh() (§11) -----------------------------------------------------------

    public function test_clear_cache_drops_request_state_for_out_of_band_writes(): void
    {
        settings()->set('inv.auto', 'A', 'string');
        settings()->set('inv.lazy', 'L', 'string', ['autoload' => false]);
        $this->assertSame(['A', 'L', 'dflt'], [settings('inv.auto'), settings('inv.lazy'), settings('inv.none', 'dflt')]);

        // Another process (or a migration) writes behind the manager.
        DB::table('cms_settings')->where('group', 'inv')->where('key', 'auto')->update(['value' => 'A2']);
        DB::table('cms_settings')->where('group', 'inv')->where('key', 'lazy')->update(['value' => 'L2']);
        DB::table('cms_settings')->insert(['group' => 'inv', 'key' => 'none', 'value' => 'N', 'type' => 'string',
            'is_public' => false, 'autoload' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['A', 'L', 'dflt'], [settings('inv.auto'), settings('inv.lazy'), settings('inv.none', 'dflt')], 'request-lifetime memo');

        settings()->clearCache();
        $this->assertSame(['A2', 'L2', 'N'], [settings('inv.auto'), settings('inv.lazy'), settings('inv.none', 'dflt')]);

        DB::table('cms_settings')->where('group', 'inv')->where('key', 'auto')->update(['value' => 'A3']);
        $this->assertSame('A3', settings()->refresh()['inv.auto']);
        $this->assertSame('A3', settings('inv.auto'));
    }

    // ---- read scope (§12) -------------------------------------------------------------------------

    public function test_leaving_the_outermost_read_scope_revalidates_but_nested_scopes_do_not(): void
    {
        settings()->set('inv.lazy', 'one', 'string', ['autoload' => false]);

        $seen = settings()->withinReadScope(function (): array {
            $a = settings('inv.lazy');
            DB::table('cms_settings')->where('group', 'inv')->where('key', 'lazy')->update(['value' => 'two']);
            $b = settings()->withinReadScope(fn () => settings('inv.lazy'));

            return [$a, $b, settings('inv.lazy')];
        });

        $this->assertSame(['one', 'one', 'one'], $seen, 'memoized for the whole outer batch');
        $this->assertSame('two', settings('inv.lazy'), 'the outermost scope exit revalidates');
    }

    // ---- lifecycle (§13) --------------------------------------------------------------------------

    public function test_a_queue_job_starts_from_the_shared_store(): void
    {
        settings()->set('inv.lazy', 'one', 'string', ['autoload' => false]);
        $this->assertSame('one', settings('inv.lazy'));
        DB::table('cms_settings')->where('group', 'inv')->where('key', 'lazy')->update(['value' => 'two']);
        $this->assertSame('one', settings('inv.lazy'));

        event(new JobProcessing('sync', $this->createMock(\Illuminate\Contracts\Queue\Job::class)));

        $this->assertSame('two', settings('inv.lazy'));
    }

    public function test_the_manager_is_one_instance_per_application_and_holds_no_static_state(): void
    {
        $this->assertSame(app('cms.settings'), app(\TheNguyen\CMS\Services\SettingsManager::class));
        $static = array_filter((new \ReflectionClass(\TheNguyen\CMS\Services\SettingsManager::class))->getProperties(), fn ($p) => $p->isStatic());
        $this->assertSame([], array_values($static));
    }

    // ---- locale (§14) -----------------------------------------------------------------------------

    public function test_localized_values_do_not_leak_across_locales_and_writes_are_visible(): void
    {
        settings()->set('general.site_name', 'Global', 'string');
        settings()->setLocalized('general.site_name', 'en', 'English');
        settings()->setLocalized('general.site_name', 'vi', 'Tiếng Việt');

        $this->assertSame('English', settings()->getLocalized('general.site_name', 'en'));
        $this->assertSame('Tiếng Việt', settings()->getLocalized('general.site_name', 'vi'));
        $this->assertSame('English', settings()->getLocalized('general.site_name', 'en'), 'no cross-locale reuse');
        $this->assertSame('Global', settings('general.site_name'), 'global value is not a localized one');

        settings()->setLocalized('general.site_name', 'vi', 'Mới');
        $this->assertSame('Mới', settings()->getLocalized('general.site_name', 'vi'));

        settings()->forgetLocalized('general.site_name', 'vi');
        // the fixture's default locale is vi, so vi now falls back to the global value; en is untouched
        $this->assertSame('vi', app('cms.language')->defaultCode());
        $this->assertSame('Global', settings()->getLocalized('general.site_name', 'vi'));
        $this->assertSame('English', settings()->getLocalized('general.site_name', 'en'));
        $this->assertNull(settings()->rawLocalizedValue('general.site_name', 'vi'));
    }

    public function test_repeated_localized_reads_load_the_translation_map_once(): void
    {
        settings()->setLocalized('general.site_name', 'en', 'English');
        settings()->clearCache();
        $q = 0;
        DB::listen(function (QueryExecuted $e) use (&$q): void {
            $q += (int) (bool) preg_match('/from ["`]cms_settings_translate["`]/i', $e->sql);
        });
        $hits = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\CacheHit::class, function ($e) use (&$hits): void {
            $hits += (int) ($e->key === 'cms.settings.translations');
        });

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('English', settings()->getLocalized('general.site_name', 'en'));
        }

        $this->assertLessThanOrEqual(1, $q, 'translation table queries');
        $this->assertSame(0, $hits, 'the translation map is not re-read from the cache store');
    }

    // ---- memory bound (§37) -----------------------------------------------------------------------

    public function test_negative_memo_is_bounded(): void
    {
        for ($i = 0; $i < 1100; $i++) {
            settings("bound.k$i");
        }
        $memo = (new \ReflectionProperty(\TheNguyen\CMS\Services\SettingsManager::class, 'lookupMemo'))->getValue(app('cms.settings'));
        $this->assertCount(1024, $memo);
        $this->assertNull(settings('bound.k1099'), 'keys past the bound are still answered correctly');
    }
}
