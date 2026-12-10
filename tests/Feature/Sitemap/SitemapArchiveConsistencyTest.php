<?php

declare(strict_types=1);

namespace Tests\Feature\Sitemap;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Sitemap\Concerns\SitemapFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Content\Extension\ContentAvailability;
use TheNguyen\CMS\Models\Content;
use TheNguyen\CMS\Models\Term;

/**
 * A category the sitemap lists never renders an empty Core archive.
 * A hub (no post of its own, eligible posts in live subcategories) lists those posts; an archive with posts
 * of its own is unchanged (direct only), and an archive the sitemap does not list stays as it was.
 */
final class SitemapArchiveConsistencyTest extends TestCase
{
    use RefreshDatabase;
    use SitemapFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSitemapSite();
    }

    private function cat(string $name, ?Term $parent = null, array $extra = []): Term
    {
        $term = app('cms.taxonomy')->createTerm('category', ['locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parent?->id] + $extra);
        $term->translations()->create(['locale' => 'en', 'name' => $name.' EN', 'slug' => Str::slug($name).'-en']);

        return $term;
    }

    private function hubPost(string $title, array $termIds, string $status = 'published'): Content
    {
        $content = app('cms.content')->create([
            'type' => 'post', 'status' => $status, 'locale' => 'vi', 'title' => $title,
            'slug' => Str::slug($title), 'content' => '<p>x</p>', 'term_ids' => $termIds,
        ], \Tests\Support\ContentFixtures::context());

        return app('cms.content')->update($content, [
            'locale' => 'en', 'title' => $title.' EN', 'slug' => Str::slug($title).'-en', 'content' => '<p>EN</p>',
        ], null, \Tests\Support\ContentFixtures::context());
    }

    /** @return list<string> category archive URLs in the sitemap */
    private function listed(): array
    {
        $out = [];
        foreach ($this->indexNames() as $name) {
            if (str_starts_with($name, 'core-categories-')) {
                array_push($out, ...$this->chunkLocs($name));
            }
        }

        return $out;
    }

    /** @return list<string> post link texts on an archive page */
    private function titles(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('~<a class="post-list__link"[^>]*>\s*(.*?)\s*</a>~s', $html, $m);

        return array_map(static fn (string $t): string => trim(html_entity_decode(strip_tags($t))), $m[1]);
    }

    private function assertEveryListedArchiveHasPosts(): void
    {
        foreach ($this->listed() as $loc) {
            $this->assertNotSame([], $this->titles(parse_url($loc, PHP_URL_PATH)), "listed in the sitemap but empty: {$loc}");
        }
    }

    public function test_direct_posts_keep_a_direct_only_archive_and_hubs_list_descendant_posts(): void
    {
        $parent = $this->cat('Parent direct');
        $this->hubPost('Direct one', [$parent->id]);
        $this->hubPost('In child of direct', [$this->cat('Child of direct', $parent)->id]);
        $hub = $this->cat('Hub');
        $this->hubPost('Child post', [$this->cat('Hub child', $hub)->id]);
        $deep = $this->cat('Deep hub');
        $this->hubPost('Grandchild post', [$this->cat('Grandchild', $this->cat('Middle', $deep))->id]);

        $this->assertSame(['Direct one'], $this->titles('/category/parent-direct'), 'unchanged: direct only');
        $this->assertSame(['Child post'], $this->titles('/category/hub'));
        $this->assertSame(['Grandchild post'], $this->titles('/category/deep-hub'));
        $this->assertSame(['Grandchild post'], $this->titles('/category/middle'));
        $this->assertSame(['Child post EN'], $this->titles('/en/category/hub-en'), 'per locale');
        $this->assertContains('http://localhost/category/hub', $this->listed());
        $this->assertContains('http://localhost/category/deep-hub', $this->listed());
        $this->assertEveryListedArchiveHasPosts();
    }

    public function test_archives_without_eligible_content_stay_empty_and_unlisted(): void
    {
        $empty = $this->cat('Empty');
        $this->cat('Empty child', $empty);
        $ineligible = $this->cat('Ineligible');
        $this->hubPost('Draft', [$this->cat('Draft child', $ineligible)->id], 'draft');
        $this->hubPost('Private', [$this->cat('Private child', $ineligible)->id], 'private');
        $later = $this->hubPost('Later', [$this->cat('Future child', $ineligible)->id]);
        Content::query()->whereKey($later->id)->update(['published_at' => now()->addDays(30)]);
        $deleted = $this->cat('Deleted branch');
        $gone = $this->cat('Gone middle', $deleted);
        $this->hubPost('Behind deleted', [$this->cat('Leaf under gone', $gone)->id]);
        app('cms.taxonomy')->deleteTerm($gone);
        app('cms.sitemap')->invalidateCore();

        foreach (['empty', 'ineligible', 'deleted-branch'] as $slug) {
            $this->assertSame([], $this->titles('/category/'.$slug), $slug);
            $this->assertNotContains('http://localhost/category/'.$slug, $this->listed(), $slug);
        }
        $this->assertEveryListedArchiveHasPosts();
    }

    public function test_an_inactive_owner_post_lists_neither_the_hub_nor_the_archive(): void
    {
        $this->smPlugin('sm-owner');
        $hub = $this->cat('Owner hub');
        $owned = $this->smCode('sm-owner')->own([
            'type' => 'post', 'status' => 'published', 'locale' => 'vi',
            'title' => 'Owned', 'slug' => 'owned', 'content' => '<p>x</p>', 'term_ids' => [$this->cat('Owner child', $hub)->id],
        ]);
        $this->assertSame(['Owned'], $this->titles('/category/owner-hub'));

        $this->smCode('sm-owner')->availability($owned->id, ContentAvailability::Unavailable);
        app('cms.sitemap')->invalidateCore();

        $this->assertNotContains('http://localhost/category/owner-hub', $this->listed());
        $this->assertSame([], $this->titles('/category/owner-hub'));
    }

    public function test_a_post_on_several_descendants_appears_once_and_tags_never_feed_a_category(): void
    {
        $hub = $this->cat('Shared hub');
        $this->hubPost('Shared', [$this->cat('Side a', $hub)->id, $this->cat('Side b', $hub)->id]);
        $tagged = $this->cat('Tag only hub');
        $tag = app('cms.taxonomy')->createTerm('tag', ['locale' => 'vi', 'name' => 'Some tag', 'slug' => 'some-tag', 'parent_id' => null]);
        $this->cat('Tag only child', $tagged);
        $this->hubPost('Tagged post', [$tag->id]);

        $this->assertSame(['Shared'], $this->titles('/category/shared-hub'), 'no duplicate');
        $this->assertSame([], $this->titles('/category/tag-only-hub'));
        $this->assertSame(['Tagged post'], $this->titles('/tag/some-tag'), 'tag archive unchanged');
        $this->assertEveryListedArchiveHasPosts();
    }

    public function test_a_noindex_hub_still_renders_its_posts_and_a_parent_cycle_terminates(): void
    {
        $hub = $this->cat('Noindex hub', extra: ['seo_robots' => 'noindex']);
        $this->hubPost('Under noindex', [$this->cat('Indexed child', $hub)->id]);
        $a = $this->cat('Cycle a');
        $b = $this->cat('Cycle b', $a);
        DB::table('cms_terms')->where('id', $a->id)->update(['parent_id' => $b->id]); // a <-> b, bypassing validation
        app('cms.sitemap')->invalidateCore();

        $this->assertNotContains('http://localhost/category/noindex-hub', $this->listed());
        $this->assertSame(['Under noindex'], $this->titles('/category/noindex-hub'));
        $this->assertSame([], $this->titles('/category/cycle-a'), 'cycle walk ends; no post anywhere');
        $this->assertEveryListedArchiveHasPosts();
    }

    public function test_hub_pagination_and_ordering_are_stable_and_complete(): void
    {
        app('cms.settings')->set('reading.posts_per_page', 2);
        $hub = $this->cat('Paged hub');
        $children = [$this->cat('Paged a', $hub), $this->cat('Paged b', $hub)];
        foreach (range(1, 5) as $i) {
            $p = $this->hubPost("Paged {$i}", [$children[$i % 2]->id]);
            Content::query()->whereKey($p->id)->update(['published_at' => now()->subDays(10 - $i)]);
        }

        $pages = [$this->titles('/category/paged-hub'), $this->titles('/category/paged-hub?page=2'), $this->titles('/category/paged-hub?page=3')];
        $this->assertSame([['Paged 5', 'Paged 4'], ['Paged 3', 'Paged 2'], ['Paged 1']], $pages, 'newest first, no loss, no duplicate');
        $this->assertSame($pages, [$this->titles('/category/paged-hub'), $this->titles('/category/paged-hub?page=2'), $this->titles('/category/paged-hub?page=3')], 'repeatable');
    }

    /**
     * The fallback is decided on the complete eligible direct-post result set,
     * never on an empty current page; a direct post that is not eligible does not count as a direct post.
     */
    public function test_the_fallback_follows_the_whole_eligible_direct_set_not_the_current_page(): void
    {
        app('cms.settings')->set('reading.posts_per_page', 1);
        $direct = $this->cat('Paged direct');
        $this->hubPost('Only direct', [$direct->id]);
        $pagedChild = $this->cat('Paged direct child', $direct);
        foreach (range(1, 3) as $i) {
            $this->hubPost("Child of paged direct {$i}", [$pagedChild->id]); // enough to fill pages 2 and 3 if it fell back
        }
        $draftOnly = $this->cat('Draft only');
        $this->hubPost('Unpublished direct', [$draftOnly->id], 'draft');
        $this->hubPost('Eligible child post', [$this->cat('Draft only child', $draftOnly)->id]);

        $this->assertSame(['Only direct'], $this->titles('/category/paged-direct'));
        $this->assertSame([], $this->titles('/category/paged-direct?page=2'), 'an empty later page never falls back');
        $this->assertSame([], $this->titles('/category/paged-direct?page=9'), 'nor an out-of-range page');
        $this->assertSame(['Eligible child post'], $this->titles('/category/draft-only'), 'an ineligible direct post is not a direct post');
        $this->assertEveryListedArchiveHasPosts();
    }

    /**
     * No N+1 regression: the hub fallback adds a bounded number of queries (one per tree level plus the
     * listing), and per listed post a hub archive costs what a direct archive costs.
     */
    public function test_the_hub_archive_adds_no_per_post_queries_over_a_direct_archive(): void
    {
        $direct = $this->cat('Count direct');
        $hub = $this->cat('Count hub');
        $child = $this->cat('Count child', $this->cat('Count middle', $hub));
        $this->hubPost('First direct', [$direct->id]);
        $this->hubPost('First hub', [$child->id]);
        $this->titles('/category/count-direct');
        $this->titles('/category/count-hub'); // warm caches

        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertNotSame([], $this->titles($url));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        [$direct1, $hub1] = [$count('/category/count-direct'), $count('/category/count-hub')];
        foreach (range(1, 6) as $i) {
            $this->hubPost("More direct {$i}", [$direct->id]);
            $this->hubPost("More hub {$i}", [$child->id]);
        }
        [$direct7, $hub7] = [$count('/category/count-direct'), $count('/category/count-hub')];

        $this->assertSame($direct7 - $direct1, $hub7 - $hub1, "per-post cost equals a direct archive (direct {$direct1}/{$direct7}, hub {$hub1}/{$hub7})");
        $this->assertLessThanOrEqual(6, $hub1 - $direct1, 'the fallback itself is bounded (empty check, tree walk, listing)');
    }
}
