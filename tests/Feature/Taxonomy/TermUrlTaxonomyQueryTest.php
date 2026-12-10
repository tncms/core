<?php

declare(strict_types=1);

namespace Tests\Feature\Taxonomy;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Models\Taxonomy;
use TheNguyen\CMS\Models\Term;

/**
 * term_url() on terms whose taxonomy relation is
 * not loaded resolves each taxonomy type once per lifetime, not once per term, and the
 * generated URLs are unchanged.
 */
final class TermUrlTaxonomyQueryTest extends TestCase
{
    use RefreshDatabase;

    private int $taxonomyQueries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CmsLanguageSeeder::class);
        if (! app('cms.language')->isActive('en')) {
            app('cms.language')->create(['code' => 'en', 'name' => 'English', 'is_default' => false, 'is_active' => true, 'sort_order' => 2]);
        }
        DB::listen(function (QueryExecuted $e): void {
            $this->taxonomyQueries += (int) (bool) preg_match('/from ["`]cms_taxonomies["`]/i', $e->sql);
        });
    }

    private function taxonomy(string $type): Taxonomy
    {
        return Taxonomy::query()->firstOrCreate(['type' => $type], ['slug' => $type, 'hierarchical' => $type === 'category', 'content_type' => 'post']);
    }

    /** @return list<int> */
    private function makeTerms(string $type, int $n, string $prefix): array
    {
        $tax = $this->taxonomy($type);
        $ids = [];
        foreach (range(1, $n) as $i) {
            $term = Term::query()->create(['taxonomy_id' => $tax->id]);
            $term->translations()->create(['locale' => 'vi', 'name' => "$prefix vi $i", 'slug' => "$prefix-vi-$i"]);
            if ($i % 2 === 1) {
                $term->translations()->create(['locale' => 'en', 'name' => "$prefix en $i", 'slug' => "$prefix-en-$i"]);
            }
            $ids[] = $term->id;
        }

        return $ids;
    }

    /** URLs from terms WITHOUT the taxonomy relation loaded (translations eager-loaded to isolate the taxonomy cost). */
    private function urls(array $ids, string $locale): array
    {
        return Term::query()->whereIn('id', $ids)->orderBy('id')->with('translations')->get()
            ->map(fn (Term $t) => term_url($t, $locale))->all();
    }

    /** Reference URLs with the taxonomy relation eager-loaded (the path that never lazy-loads). */
    private function referenceUrls(array $ids, string $locale): array
    {
        return Term::query()->whereIn('id', $ids)->orderBy('id')->with(['translations', 'taxonomy'])->get()
            ->map(fn (Term $t) => term_url($t, $locale))->all();
    }

    public function test_taxonomy_lookups_do_not_grow_with_the_number_of_terms(): void
    {
        foreach ([1, 6, 20] as $n) {
            $ids = $this->makeTerms('category', $n, "n$n");
            foreach (['vi', 'en'] as $locale) {
                $expected = $this->referenceUrls($ids, $locale);
                $this->taxonomyQueries = 0;
                $this->assertSame($expected, $this->urls($ids, $locale), "$n terms $locale: same URLs");
                $this->assertLessThanOrEqual(1, $this->taxonomyQueries, "$n terms $locale: taxonomy queries");
            }
        }
    }

    public function test_distinct_taxonomies_cost_at_most_one_lookup_each(): void
    {
        $ids = array_merge($this->makeTerms('category', 5, 'cat'), $this->makeTerms('tag', 5, 'tag'));
        $expected = $this->referenceUrls($ids, 'vi');
        app('cms.localization.content_url')->flushTaxonomyTypes();
        $this->taxonomyQueries = 0;

        $urls = $this->urls($ids, 'vi');

        $this->assertSame($expected, $urls);
        $this->assertLessThanOrEqual(2, $this->taxonomyQueries);
        $this->assertNotSame($urls[0], $urls[5]);
    }

    public function test_urls_keep_locale_base_and_fallback_semantics(): void
    {
        $ids = array_merge($this->makeTerms('category', 2, 'loc'), $this->makeTerms('tag', 2, 'loctag'));
        $vi = $this->urls($ids, 'vi');
        $en = $this->urls($ids, 'en');

        $this->assertSame($this->referenceUrls($ids, 'vi'), $vi);
        $this->assertSame($this->referenceUrls($ids, 'en'), $en);
        $this->assertStringContainsString('loc-vi-1', $vi[0]);
        $this->assertStringContainsString('loc-en-1', $en[0]);
        $this->assertStringNotContainsString('loc-vi-1', $en[0], 'no cross-locale slug');
        $this->assertSame('#', $en[1], 'no en translation: legacy sentinel unchanged');
        $this->assertStringContainsString('loctag-vi-1', $vi[2]);
    }

    public function test_taxonomy_writes_and_queue_jobs_drop_the_memo(): void
    {
        $tax = $this->taxonomy('category');
        $ids = $this->makeTerms('category', 1, 'inv');
        $asCategory = $this->urls($ids, 'vi');

        $tax->update(['type' => 'tag']); // same process, through the model
        $this->assertSame($this->referenceUrls($ids, 'vi'), $this->urls($ids, 'vi'));
        $this->assertNotSame($asCategory, $this->urls($ids, 'vi'), 'the new type is used');

        DB::table('cms_taxonomies')->where('id', $tax->id)->update(['type' => 'category']); // another process
        event(new JobProcessing('sync', $this->createMock(\Illuminate\Contracts\Queue\Job::class)));
        $this->assertSame($asCategory, $this->urls($ids, 'vi'));
    }

    public function test_the_service_keeps_no_static_state(): void
    {
        $static = array_filter((new \ReflectionClass(\TheNguyen\CMS\Services\LocalizedContentUrlService::class))->getProperties(), fn ($p) => $p->isStatic());
        $this->assertSame([], array_values($static));
    }
}
