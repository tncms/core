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
 * A category archive whose listed posts sit only on descendant categories (a silo
 * hub) is listed like an archive with direct posts. Every existing restriction still applies to
 * the posts, the archive's own slug and robots policy decide its row, and only live (not soft-deleted)
 * terms of the same taxonomy link a post to an ancestor, at any depth.
 */
final class SitemapSiloEligibilityTest extends TestCase
{
    use RefreshDatabase;
    use SitemapFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSitemapSite();
    }

    private function cat(string $name, ?Term $parent = null, bool $english = true, array $extra = []): Term
    {
        $term = app('cms.taxonomy')->createTerm('category', ['locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parent?->id] + $extra);

        if ($english) {
            $term->translations()->create(['locale' => 'en', 'name' => $name.' EN', 'slug' => Str::slug($name).'-en']);
        }

        return $term;
    }

    private function silo(string $title, array $termIds, string $status = 'published', bool $english = true): Content
    {
        $content = app('cms.content')->create([
            'type' => 'post', 'status' => $status, 'locale' => 'vi', 'title' => $title,
            'slug' => Str::slug($title), 'content' => '<p>x</p>', 'term_ids' => $termIds,
        ], \Tests\Support\ContentFixtures::context());

        if ($english) {
            $content = app('cms.content')->update($content, [
                'locale' => 'en', 'title' => $title.' EN', 'slug' => Str::slug($title).'-en', 'content' => '<p>EN</p>',
            ], null, \Tests\Support\ContentFixtures::context());
        }

        return $content;
    }

    /** @return list<string> */
    private function locs(string $set = 'categories'): array
    {
        $out = [];
        foreach ($this->indexNames() as $name) {
            if (str_starts_with($name, 'core-'.$set.'-')) {
                array_push($out, ...$this->chunkLocs($name));
            }
        }

        return $out;
    }

    private function vi(string $slug): string
    {
        return 'http://localhost/category/'.$slug;
    }

    private function en(string $slug): string
    {
        return 'http://localhost/en/category/'.$slug.'-en';
    }

    // 1, 10, 20
    public function test_a_hub_with_posts_only_on_a_child_is_listed_and_direct_archives_stay(): void
    {
        $hub = $this->cat('Gift ideas');
        $child = $this->cat('Birthday gifts', $hub);
        $direct = $this->cat('Direct');
        $this->silo('Cake gift', [$child->id]);
        $this->silo('Direct post', [$direct->id]);

        $locs = $this->locs();
        foreach (['gift-ideas', 'birthday-gifts', 'direct'] as $slug) {
            $this->assertContains($this->vi($slug), $locs);
            $this->assertContains($this->en($slug), $locs);
        }
    }

    // 2, 4, 9
    public function test_a_hub_whose_descendants_hold_no_listed_post_is_not_listed(): void
    {
        $empty = $this->cat('Empty hub');
        $this->cat('Empty child', $empty);
        $drafts = $this->cat('Draft hub');
        $this->silo('Only draft', [$this->cat('Draft child', $drafts)->id], 'draft');
        $private = $this->cat('Private hub');
        $this->silo('Only private', [$this->cat('Private child', $private)->id], 'private');
        $future = $this->cat('Future hub');
        $scheduled = $this->silo('Later', [$this->cat('Future child', $future)->id]);
        Content::query()->whereKey($scheduled->id)->update(['published_at' => now()->addDays(30)]);
        app('cms.sitemap')->invalidateCore();

        $locs = $this->locs();
        foreach (['empty-hub', 'empty-child', 'draft-hub', 'draft-child', 'private-hub', 'private-child', 'future-hub', 'future-child'] as $slug) {
            $this->assertNotContains($this->vi($slug), $locs, $slug);
        }
    }

    // 3, 8, 13
    public function test_eligibility_is_decided_per_locale_for_the_post_and_the_hub(): void
    {
        $language = app('cms.language');
        $language->create(['code' => 'fr', 'name' => 'French', 'is_active' => true, 'sort_order' => 3]);
        $language->create(['code' => 'de', 'name' => 'German', 'is_active' => true, 'sort_order' => 4]);

        $hub = $this->cat('Occasions');
        $hub->translations()->create(['locale' => 'fr', 'name' => 'Occasions FR', 'slug' => 'occasions-fr']);
        $hub->translations()->create(['locale' => 'de', 'name' => 'Anlaesse', 'slug' => 'anlaesse']);
        $child = $this->cat('Weddings', $hub);
        $child->translations()->create(['locale' => 'fr', 'name' => 'Mariages', 'slug' => 'mariages']);
        $child->translations()->create(['locale' => 'de', 'name' => 'Hochzeiten', 'slug' => 'hochzeiten']);
        $noEnHub = $this->cat('Vi only hub', english: false);
        $this->silo('Vi and en post', [$this->cat('Bilingual child', $noEnHub)->id]);

        $post = $this->silo('Wedding post', [$child->id], english: false);
        app('cms.content')->update($post, ['locale' => 'fr', 'title' => 'FR', 'slug' => 'mariage-fr', 'content' => '<p>FR</p>'], null, \Tests\Support\ContentFixtures::context());

        $locs = $this->locs();
        $this->assertContains($this->vi('occasions'), $locs);
        $this->assertContains('http://localhost/fr/category/occasions-fr', $locs);
        $this->assertNotContains($this->en('occasions'), $locs, 'no en post anywhere below the hub');
        $this->assertNotContains('http://localhost/de/category/anlaesse', $locs, 'no de post anywhere below the hub');
        $this->assertContains($this->vi('vi-only-hub'), $locs);
        $this->assertNotContains($this->en('vi-only-hub'), $locs, 'the hub has no en slug');
        $this->assertContains($this->en('bilingual-child'), $locs);
    }

    // 5
    public function test_an_unavailable_owner_post_does_not_make_a_hub_eligible(): void
    {
        $this->smPlugin('sm-owner');
        $hub = $this->cat('Owner hub');
        $owned = $this->smCode('sm-owner')->own([
            'type' => 'post', 'status' => 'published', 'locale' => 'vi',
            'title' => 'Owned', 'slug' => 'owned', 'content' => '<p>x</p>', 'term_ids' => [$this->cat('Owner child', $hub)->id],
        ]);
        $this->assertContains($this->vi('owner-hub'), $this->locs());

        $this->smCode('sm-owner')->availability($owned->id, ContentAvailability::Unavailable);

        $this->assertNotContains($this->vi('owner-hub'), $this->locs());
    }

    // 6, 14
    public function test_soft_deleted_terms_never_link_a_post_to_an_ancestor(): void
    {
        $hub = $this->cat('Gifts for');
        $child = $this->cat('For mum', $hub);
        $this->silo('Mum post', [$child->id]);
        $root = $this->cat('Root');
        $middle = $this->cat('Middle', $root);
        $this->silo('Leaf post', [$this->cat('Leaf', $middle)->id]);
        $this->assertContains($this->vi('gifts-for'), $this->locs());
        $this->assertContains($this->vi('root'), $this->locs());

        app('cms.taxonomy')->deleteTerm($child);
        app('cms.taxonomy')->deleteTerm($middle);

        $locs = $this->locs();
        $this->assertNotContains($this->vi('gifts-for'), $locs);
        $this->assertNotContains($this->vi('root'), $locs, 'a deleted intermediate cuts the branch');
        $this->assertContains($this->vi('leaf'), $locs, 'the leaf keeps its own posts');

        Term::withTrashed()->whereKey($middle->id)->firstOrFail()->restore();
        $this->assertContains($this->vi('root'), $this->locs(), 'restoring the branch lists the hub again');
    }

    // 7
    public function test_a_noindex_hub_is_not_listed_but_its_child_is(): void
    {
        $hub = $this->cat('Noindex hub', extra: ['seo_robots' => 'noindex']);
        $this->silo('Child post', [$this->cat('Indexed child', $hub)->id]);

        $locs = $this->locs();
        $this->assertNotContains($this->vi('noindex-hub'), $locs);
        $this->assertContains($this->vi('indexed-child'), $locs);
    }

    // 11
    public function test_every_ancestor_of_a_grandchild_post_is_listed(): void
    {
        $root = $this->cat('Gift etiquette');
        $child = $this->cat('Wrapping', $root);
        $grandchild = $this->cat('Paper', $child);
        $this->silo('Paper post', [$grandchild->id]);

        $locs = $this->locs();
        foreach (['gift-etiquette', 'wrapping', 'paper'] as $slug) {
            $this->assertContains($this->vi($slug), $locs, $slug);
        }
    }

    // 12, 18
    public function test_a_post_on_several_descendants_lists_each_archive_once(): void
    {
        $hub = $this->cat('Shared hub');
        $a = $this->cat('Branch a', $hub);
        $b = $this->cat('Branch b', $hub);
        $this->silo('Shared post', [$a->id, $b->id, $hub->id]);

        $locs = $this->locs();
        $this->assertSame(1, count(array_keys($locs, $this->vi('shared-hub'), true)));
        $this->assertSame(array_values(array_unique($locs)), $locs, 'no duplicate URL');
    }

    // 15
    public function test_a_malformed_parent_cycle_terminates(): void
    {
        $a = $this->cat('Cycle a');
        $b = $this->cat('Cycle b', $a);
        $c = $this->cat('Cycle c');
        $this->silo('Cycle post', [$b->id]);
        DB::table('cms_terms')->where('id', $a->id)->update(['parent_id' => $b->id]); // a <-> b, bypassing validation
        app('cms.sitemap')->invalidateCore();

        $locs = $this->locs();
        $this->assertContains($this->vi('cycle-a'), $locs);
        $this->assertContains($this->vi('cycle-b'), $locs);
        $this->assertNotContains($this->vi('cycle-c'), $locs);
    }

    // 16
    public function test_tags_and_cross_taxonomy_parents_are_unchanged(): void
    {
        $tag = app('cms.taxonomy')->createTerm('tag', ['locale' => 'vi', 'name' => 'Tag rong', 'slug' => 'tag-rong']);
        $usedTag = app('cms.taxonomy')->createTerm('tag', ['locale' => 'vi', 'name' => 'Tag dung', 'slug' => 'tag-dung']);
        $hub = $this->cat('Tag parent');
        DB::table('cms_terms')->where('id', $usedTag->id)->update(['parent_id' => $hub->id]); // never allowed by Core
        $this->silo('Tagged', [$usedTag->id], english: false);
        app('cms.sitemap')->invalidateCore();

        $tags = $this->locs('tags');
        $this->assertNotContains('http://localhost/tag/tag-rong', $tags);
        $this->assertContains('http://localhost/tag/tag-dung', $tags);
        $this->assertNotContains($this->vi('tag-parent'), $this->locs(), 'a tag post never counts for a category');
        $this->assertNotNull($tag);
    }

    // 17, 18
    public function test_pagination_splits_hubs_and_children_without_loss_or_duplicates(): void
    {
        config(['cms.sitemap.chunk_size' => 500]);
        $taxonomy = (int) DB::table('cms_taxonomies')->where('type', 'category')->value('id');
        $post = $this->silo('Everywhere', [], english: false);
        $now = now();
        $children = [];
        foreach (range(1, 260) as $i) {
            $hub = DB::table('cms_terms')->insertGetId(['taxonomy_id' => $taxonomy, 'parent_id' => null, 'sort_order' => 0, 'count' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $child = DB::table('cms_terms')->insertGetId(['taxonomy_id' => $taxonomy, 'parent_id' => $hub, 'sort_order' => 0, 'count' => 0, 'created_at' => $now, 'updated_at' => $now]);
            foreach ([$hub => "bulk-hub-{$i}", $child => "bulk-child-{$i}"] as $id => $slug) {
                DB::table('cms_term_translations')->insert(['term_id' => $id, 'locale' => 'vi', 'name' => $slug, 'slug' => $slug, 'created_at' => $now, 'updated_at' => $now]);
            }
            $children[] = ['content_id' => $post->id, 'term_id' => $child];
        }
        DB::table('cms_content_terms')->insert($children);
        app('cms.sitemap')->invalidateCore();

        $names = array_values(array_filter($this->indexNames(), static fn (string $n): bool => str_starts_with($n, 'core-categories-vi-')));
        $this->assertGreaterThanOrEqual(2, count($names));
        $locs = [];
        foreach ($names as $name) {
            $chunk = $this->chunkLocs($name);
            $this->assertLessThanOrEqual(500, count($chunk));
            array_push($locs, ...$chunk);
        }
        $this->assertCount(520, $locs);
        $this->assertCount(520, array_unique($locs));
        $this->assertContains($this->vi('bulk-hub-1'), $locs);
        $this->assertContains($this->vi('bulk-hub-260'), $locs);
    }

    // 19
    public function test_relevant_changes_update_the_listing(): void
    {
        $hub = $this->cat('Changing hub');
        $child = $this->cat('Changing child', $hub);
        $other = $this->cat('Other hub');
        $elsewhere = $this->cat('Elsewhere');
        $post = $this->silo('Moving post', [$elsewhere->id]);
        $this->assertNotContains($this->vi('changing-hub'), $this->locs());

        app('cms.content')->update($post, ['term_ids' => [$child->id]], null, \Tests\Support\ContentFixtures::context());
        $this->assertContains($this->vi('changing-hub'), $this->locs(), 'moving the post under the hub');

        app('cms.taxonomy')->updateTerm($child, ['locale' => 'vi', 'name' => 'Changing child', 'slug' => 'changing-child', 'parent_id' => $other->id]);
        $locs = $this->locs();
        $this->assertNotContains($this->vi('changing-hub'), $locs, 're-parenting the child');
        $this->assertContains($this->vi('other-hub'), $locs);

        app('cms.taxonomy')->updateTerm($other->fresh(), ['locale' => 'vi', 'name' => 'Other hub', 'slug' => 'other-hub', 'seo_robots' => 'noindex']);
        $this->assertNotContains($this->vi('other-hub'), $this->locs(), 'noindex on the hub');

        app('cms.content')->update($post, ['status' => 'draft'], null, \Tests\Support\ContentFixtures::context());
        $this->assertNotContains($this->vi('changing-child'), $this->locs(), 'unpublishing');
    }

    public function test_the_child_query_count_does_not_grow_with_depth_or_terms(): void
    {
        $counts = [];
        foreach ([2, 12] as $n) {
            $parent = null;
            foreach (range(1, $n) as $i) {
                $parent = $this->cat("Depth {$n} {$i}", $parent, english: false);
            }
            $this->silo("Deep {$n}", [$parent->id], english: false);
            $this->get('/sitemap.xml')->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/sitemaps/core-categories-vi-1.xml')->assertOk()->streamedContent();
            $counts[$n] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame($counts[2], $counts[12], 'bounded queries per child: '.json_encode($counts));
        $this->assertContains($this->vi('depth-12-1'), $this->locs());
    }
}
