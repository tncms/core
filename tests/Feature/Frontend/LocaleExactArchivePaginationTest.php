<?php

declare(strict_types=1);

namespace Tests\Feature\Frontend;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\Sitemap\Concerns\SitemapFixtures;
use Tests\Support\ContentFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Content\Extension\ContentAvailability;
use TheNguyen\CMS\Models\Content;
use TheNguyen\CMS\Models\Term;
use TheNguyen\CMS\Services\ThemeManager;

/**
 * A public term archive paginates only posts that
 * have a translation in the request locale, so totals, last page and every page match what the
 * theme can render. Fixtures use the public Core content/taxonomy APIs.
 */
final class LocaleExactArchivePaginationTest extends TestCase
{
    use RefreshDatabase;
    use SitemapFixtures;

    private string $theme = 'c42a-archive-probe';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSitemapSite(english: true);
        settings()->set('reading.posts_per_page', 10, 'integer');

        $dir = base_path('themes/'.$this->theme);
        foreach (['layouts', 'posts', 'archives', 'pages'] as $d) {
            File::ensureDirectoryExists($dir.'/views/'.$d);
        }
        File::put($dir.'/views/pages/page.blade.php', 'PAGE');
        File::put($dir.'/views/posts/post.blade.php', 'POST');
        File::put($dir.'/theme.json', (string) json_encode(['name' => $this->theme, 'slug' => $this->theme, 'version' => '1.0.0', 'author' => 't']));
        File::put($dir.'/views/layouts/master.blade.php', '@yield("content")');
        // Emits the paginator state and, per item, its id and its URL in the request locale.
        File::put($dir.'/views/archives/index.blade.php',
            'ARCHIVE|TOTAL:{{ $posts->total() }}|LAST:{{ $posts->lastPage() }}|COUNT:{{ $posts->count() }}|ITEMS:@foreach($posts as $p){{ $p->id }}={{ content_url($p) }};@endforeach|END');
        $this->assertTrue(app(ThemeManager::class)->activate($this->theme, \Tests\Support\TrustedLifecycle::actor()), 'probe theme activates');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.$this->theme));
        File::deleteDirectory(public_path('themes/'.$this->theme));
        parent::tearDown();
    }

    // ---- fixtures ---------------------------------------------------------------------------

    private function term(string $taxonomy, string $vi, string $en): Term
    {
        $term = app('cms.taxonomy')->createTerm($taxonomy, ['locale' => 'vi', 'name' => $vi, 'slug' => Str::slug($vi)]);
        $term->translations()->create(['locale' => 'en', 'name' => $en, 'slug' => Str::slug($en)]);

        return $term;
    }

    /** @param list<int> $termIds */
    private function makePost(string $locale, string $title, int $ageMinutes, array $termIds, string $status = 'published'): Content
    {
        return app('cms.content')->create([
            'type' => 'post', 'status' => $status, 'locale' => $locale,
            'title' => $title, 'slug' => Str::slug($title), 'content' => '<p>'.$title.'</p>',
            'published_at' => now()->subMinutes($ageMinutes), 'term_ids' => $termIds,
        ], ContentFixtures::context());
    }

    private function linkEnglish(Content $post, string $title): void
    {
        app('cms.content')->update($post, [
            'locale' => 'en', 'title' => $title, 'slug' => Str::slug($title), 'content' => '<p>'.$title.'</p>',
        ], null, ContentFixtures::context());
    }

    /**
     * The handoff corpus: 12 vi-only posts, 12 independent newer en-only posts, then 6 of the
     * vi posts get linked en translations (24 identities, 12 vi, 18 en translations).
     *
     * @return array{term: Term, vi: list<Content>, en: list<Content>}
     */
    private function handoffCorpus(string $taxonomy = 'category'): array
    {
        $term = $this->term($taxonomy, 'Am thuc '.$taxonomy, 'Food '.$taxonomy);
        $vi = [];
        $en = [];
        for ($i = 1; $i <= 12; $i++) {
            $vi[] = $this->makePost('vi', "Bai viet {$taxonomy} {$i}", 1000 + $i, [$term->id]);
            $en[] = $this->makePost('en', "English only {$taxonomy} {$i}", 100 + $i, [$term->id]);
        }
        foreach (array_slice($vi, 0, 6) as $k => $post) {
            $this->linkEnglish($post, "Linked {$taxonomy} ".($k + 1));
        }

        return ['term' => $term, 'vi' => $vi, 'en' => $en];
    }

    /** @return array{status: int, total: int, last: int, count: int, items: array<int, string>} */
    private function archive(string $url): array
    {
        app('cms.localization.current_resource')->clear();
        app('cms.seo')->reset();
        $response = $this->get($url);
        $html = (string) $response->getContent();
        $state = ['status' => $response->getStatusCode(), 'total' => -1, 'last' => -1, 'count' => -1, 'items' => []];
        if (preg_match('/TOTAL:(\d+)\|LAST:(\d+)\|COUNT:(\d+)\|ITEMS:(.*?)\|END/s', $html, $m)) {
            $state['total'] = (int) $m[1];
            $state['last'] = (int) $m[2];
            $state['count'] = (int) $m[3];
            foreach (array_filter(explode(';', $m[4])) as $pair) {
                [$id, $itemUrl] = explode('=', $pair, 2);
                $state['items'][(int) $id] = $itemUrl;
            }
        }

        return $state;
    }

    private function path(Term $term, string $locale): string
    {
        return (string) parse_url(term_url($term, $locale), PHP_URL_PATH);
    }

    /** @param array<int, string> $items */
    private function assertAllRenderable(array $items, string $message): void
    {
        foreach ($items as $id => $url) {
            $this->assertNotSame('#', $url, "{$message}: item #{$id} has no URL in the request locale");
        }
    }

    // ---- G-1 acceptance (handoff fixture) ---------------------------------------------------

    public function test_vietnamese_archive_paginates_only_vietnamese_posts(): void
    {
        $c = $this->handoffCorpus();
        $base = $this->path($c['term'], 'vi');

        $p1 = $this->archive($base);
        $p2 = $this->archive($base.'?page=2');

        $this->assertSame(200, $p1['status']);
        $this->assertSame([12, 2, 10], [$p1['total'], $p1['last'], $p1['count']], 'vi page 1');
        $this->assertSame([12, 2, 2], [$p2['total'], $p2['last'], $p2['count']], 'vi page 2');
        $this->assertAllRenderable($p1['items'] + $p2['items'], 'vi');
        $this->assertSame([], array_intersect_key($p1['items'], $p2['items']), 'no identity on two pages');
        $this->assertEqualsCanonicalizing(array_map(fn (Content $p) => $p->id, $c['vi']), array_keys($p1['items'] + $p2['items']));
    }

    public function test_english_archive_paginates_english_and_linked_posts(): void
    {
        $c = $this->handoffCorpus();
        $base = $this->path($c['term'], 'en');
        $this->assertStringStartsWith('/en/', $base);

        $p1 = $this->archive($base);
        $p2 = $this->archive($base.'?page=2');

        $this->assertSame([18, 2, 10], [$p1['total'], $p1['last'], $p1['count']], 'en page 1');
        $this->assertSame([18, 2, 8], [$p2['total'], $p2['last'], $p2['count']], 'en page 2');
        $this->assertAllRenderable($p1['items'] + $p2['items'], 'en');
        $this->assertSame([], array_intersect_key($p1['items'], $p2['items']));
        $expected = array_merge(array_map(fn (Content $p) => $p->id, $c['en']), array_map(fn (Content $p) => $p->id, array_slice($c['vi'], 0, 6)));
        $this->assertEqualsCanonicalizing($expected, array_keys($p1['items'] + $p2['items']));
        // Order stays newest first: the 10 newest are the en-only posts.
        $this->assertSame(array_map(fn (Content $p) => $p->id, array_slice($c['en'], 0, 10)), array_keys($p1['items']));
    }

    public function test_tag_archives_follow_the_same_rule(): void
    {
        $c = $this->handoffCorpus('tag');

        $vi = $this->archive($this->path($c['term'], 'vi'));
        $en = $this->archive($this->path($c['term'], 'en').'?page=2');

        $this->assertSame([12, 2, 10], [$vi['total'], $vi['last'], $vi['count']]);
        $this->assertSame([18, 2, 8], [$en['total'], $en['last'], $en['count']]);
        $this->assertAllRenderable($vi['items'] + $en['items'], 'tag');
    }

    public function test_out_of_range_page_keeps_the_existing_contract(): void
    {
        $c = $this->handoffCorpus();
        $base = $this->path($c['term'], 'en');

        $page = $this->archive($base.'?page=3');

        $this->assertSame(200, $page['status'], 'existing contract: an out-of-range page renders, empty');
        $this->assertSame([18, 2, 0], [$page['total'], $page['last'], $page['count']]);
    }

    public function test_out_of_range_page_canonical_follows_the_corrected_paginator(): void
    {
        $c = $this->handoffCorpus();
        $base = $this->path($c['term'], 'en');

        $this->assertTrue(app(ThemeManager::class)->activate('default', \Tests\Support\TrustedLifecycle::actor()), 'the shipped theme owns <head>');
        app('cms.localization.current_resource')->clear();
        app('cms.seo')->reset();
        $html = (string) $this->get($base.'?page=3')->getContent();
        preg_match_all('/<link rel="canonical" href="([^"]*)"/', $html, $m);

        $this->assertCount(1, $m[1]);
        $canonical = parse_url($m[1][0]);
        // page 3 is beyond the real last page (2), so the canonical drops the page (existing contract).
        $this->assertSame($base, $canonical['path'] ?? null);
        $this->assertArrayNotHasKey('query', $canonical);
    }

    // ---- regression fixtures ----------------------------------------------------------------

    public function test_status_publication_and_single_page_cases(): void
    {
        $term = $this->term('category', 'Hon hop', 'Mixed');
        $this->makePost('vi', 'Da dang', 10, [$term->id]);
        $this->makePost('vi', 'Ban nhap', 20, [$term->id], 'draft');
        $this->makePost('vi', 'Hen gio', -600, [$term->id]);
        $this->makePost('en', 'English one', 30, [$term->id]);

        $vi = $this->archive($this->path($term, 'vi'));
        $en = $this->archive($this->path($term, 'en'));

        $this->assertSame([1, 1, 1], [$vi['total'], $vi['last'], $vi['count']], 'draft and future excluded');
        $this->assertSame([1, 1, 1], [$en['total'], $en['last'], $en['count']]);
    }

    public function test_an_archive_with_no_post_in_the_locale_is_empty(): void
    {
        $term = $this->term('category', 'Chi tieng Viet', 'Vietnamese only');
        $this->makePost('vi', 'Chi co tieng Viet', 10, [$term->id]);

        $en = $this->archive($this->path($term, 'en'));

        $this->assertSame(200, $en['status']);
        $this->assertSame([0, 1, 0], [$en['total'], $en['last'], $en['count']]);
    }

    public function test_extension_owned_posts_keep_discoverability_and_need_the_locale(): void
    {
        $term = $this->term('category', 'So huu', 'Owned');
        $this->smPlugin('sm-owner');
        $own = fn (string $title, int $age) => $this->smCode('sm-owner')->own([
            'type' => 'post', 'status' => 'published', 'locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title),
            'content' => '<p>x</p>', 'published_at' => now()->subMinutes($age), 'term_ids' => [$term->id],
        ]);
        $visible = $own('Owned visible', 10);
        $hidden = $own('Owned hidden', 20);
        $this->smCode('sm-owner')->availability($hidden->id, ContentAvailability::Unavailable);
        $this->makePost('en', 'Core english', 30, [$term->id]);

        $vi = $this->archive($this->path($term, 'vi'));
        $en = $this->archive($this->path($term, 'en'));

        $this->assertSame([$visible->id], array_keys($vi['items']), 'active owner, available: listed in its locale only');
        $this->assertSame(1, $vi['total']);
        $this->assertArrayNotHasKey($visible->id, $en['items'], 'an active owner does not make an untranslated post listable');
        $this->assertSame(1, $en['total']);
    }

    public function test_the_archive_query_filters_the_locale_in_sql_before_pagination(): void
    {
        $c = $this->handoffCorpus();
        $base = $this->path($c['term'], 'vi');
        $this->archive($base); // warm caches

        app('cms.localization.current_resource')->clear();
        app('cms.seo')->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($base.'?page=2');
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        // Identifier quoting differs per driver ("x" on SQLite, `x` on MySQL); compare unquoted.
        $sql = static fn (array $q): string => str_replace(['"', '`'], '', $q['query']);
        $archive = array_values(array_filter($log, fn (array $q) => str_contains($sql($q), 'cms_content_terms')
            && str_contains($sql($q), 'type = ?') && ! str_contains($sql($q), 'cms_content_translations.content_id in')));
        $this->assertCount(2, $archive, 'one count query and one page query');
        foreach ($archive as $q) {
            $this->assertStringContainsString('exists (select * from cms_content_translations', $sql($q));
            // Eligibility mirrors Content::localeSlug(): a NULL or empty slug has no URL.
            $this->assertStringContainsString('slug is not null and slug != ?', $sql($q));
            $this->assertContains('vi', $q['bindings']);
            $this->assertContains('', $q['bindings'], 'the empty slug is a bound parameter');
        }

        if (getenv('C42A_MEASURE')) {
            fwrite(STDERR, "\nC42A_MEASURE statements=".count($log)."\n".implode("\n", array_column($archive, 'query'))."\n");
        }
    }

    public function test_rendering_a_page_issues_no_per_item_queries(): void
    {
        $c = $this->handoffCorpus();
        $count = function (string $url): int {
            app('cms.localization.current_resource')->clear();
            app('cms.seo')->reset();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $vi = $this->path($c['term'], 'vi');
        $en = $this->path($c['term'], 'en');
        $count($vi); // warm caches

        // 10 items and 2 items (vi), 10 and 8 items (en): the statement count does not grow with items.
        $this->assertSame($count($vi), $count($vi.'?page=2'));
        $this->assertSame($count($en), $count($en.'?page=2'));
    }
}
