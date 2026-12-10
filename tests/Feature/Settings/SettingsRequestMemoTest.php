<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * After the first
 * resolution in one manager lifetime, N repeated unchanged reads must not cost
 * O(N) cache-store reads or cms_settings queries — for hits and misses alike.
 */
final class SettingsRequestMemoTest extends TestCase
{
    use RefreshDatabase;

    private const N = 20;

    /** @var array{settings: int, cache_reads: int, cache_table: int} */
    private array $count = ['settings' => 0, 'cache_reads' => 0, 'cache_table' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        settings()->set('memo.auto', 'A', 'string');                              // autoload
        settings()->set('memo.lazy', 'L', 'string', ['autoload' => false]);       // non-autoload
        settings()->set('memo.nullish', null, 'string', ['autoload' => false]);   // stored null
        settings()->clearCache();
        $this->instrument();
    }

    // ---- repeated autoload reads --------------------------------------------------------------

    public function test_gl01_repeated_autoload_reads_hit_the_cache_store_once(): void
    {
        for ($i = 0; $i < self::N; $i++) {
            $this->assertSame('A', settings('memo.auto'));
        }

        $this->assertSame(1, $this->count['cache_reads'], 'autoload map cache reads for '.self::N.' reads: '.$this->count['cache_reads']);
    }

    public function test_gl01_with_the_database_cache_store(): void
    {
        config(['cache.default' => 'database']);
        app('cache')->forgetDriver('database');
        $this->app->forgetInstance('cms.settings');
        $this->zeroCounters();

        for ($i = 0; $i < self::N; $i++) {
            $this->assertSame('A', settings('memo.auto'));
        }

        // first read: cache miss select + autoload select + cache write (upsert) — then nothing
        $this->assertLessThanOrEqual(3, $this->count['cache_table'], 'cache-table queries for '.self::N.' reads: '.$this->count['cache_table']);
        $this->assertLessThanOrEqual(1, $this->count['settings'], 'cms_settings queries: '.$this->count['settings']);
    }

    // ---- repeated non-autoload reads ----------------------------------------------------------

    public function test_gl02_repeated_existing_non_autoload_reads_query_once(): void
    {
        for ($i = 0; $i < self::N; $i++) {
            $this->assertSame('L', settings('memo.lazy'));
            $this->assertTrue(settings()->has('memo.lazy'));
        }

        // one autoload-map select + one lookup, independent of N
        $this->assertSame(2, $this->count['settings'], 'cms_settings queries for '.self::N.' get+has: '.$this->count['settings']);
    }

    public function test_gl02_repeated_missing_reads_are_negatively_memoized(): void
    {
        for ($i = 0; $i < self::N; $i++) {
            $this->assertFalse(settings()->has('memo.absent'));
            $this->assertSame('dflt', settings('memo.absent', 'dflt'));
            $this->assertNull(settings('memo.absent'));
        }

        // one autoload-map select + one (negative) lookup, independent of N
        $this->assertSame(2, $this->count['settings'], 'cms_settings queries for '.self::N.' has+get+get of a missing key: '.$this->count['settings']);
    }

    public function test_a_stored_null_is_a_hit_not_a_miss(): void
    {
        for ($i = 0; $i < self::N; $i++) {
            $this->assertTrue(settings()->has('memo.nullish'));
            $this->assertNull(settings('memo.nullish', 'dflt'), 'a stored null is returned, not the default');
        }

        $this->assertSame(2, $this->count['settings']);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function instrument(): void
    {
        DB::listen(function (QueryExecuted $q): void {
            if (preg_match('/["`]cms_settings["`]/', $q->sql)) {
                $this->count['settings']++;
            }
            if (preg_match('/["`]cache["`]/', $q->sql)) {
                $this->count['cache_table']++;
            }
        });
        $cacheRead = function (CacheHit|CacheMissed $e): void {
            if ($e->key === 'cms.settings.autoload') {
                $this->count['cache_reads']++;
            }
        };
        Event::listen(CacheHit::class, $cacheRead);
        Event::listen(CacheMissed::class, $cacheRead);
    }

    private function zeroCounters(): void
    {
        $this->count = ['settings' => 0, 'cache_reads' => 0, 'cache_table' => 0];
    }
}
