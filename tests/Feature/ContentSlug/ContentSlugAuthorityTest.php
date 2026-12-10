<?php

declare(strict_types=1);

namespace Tests\Feature\ContentSlug;

use App\Filament\Admin\Resources\PageResource\Pages\CreatePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\ContentAuthority\Concerns\ContentAuthorityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\ContentAuthority\ContentWriteContext;
use TheNguyen\CMS\ContentAuthority\ContentWriteException;
use TheNguyen\CMS\Models\Content;

/**
 * The content slug lifecycle a consumer plugin relies on:
 * the default slug comes from the title it is given, an existing slug is stable across title
 * edits and re-publishing, an explicit slug is normalised and kept, uniqueness is per locale
 * and a slug still held by soft-deleted content never turns into an uncaught duplicate-key error.
 */
final class ContentSlugAuthorityTest extends TestCase
{
    use ContentAuthorityFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSite();
        $this->useAuthorityFixturePlugins();
    }

    private function makePost(array $data): Content
    {
        $this->actingAs($this->superAdmin());

        return $this->contents()->create($data + ['type' => 'post', 'status' => 'draft', 'locale' => 'vi', 'content' => '<p>Body</p>'],
            ContentWriteContext::interactive())->refresh();
    }

    private function slugOf(Content $content, string $locale = 'vi'): ?string
    {
        return DB::table('cms_content_translations')->where('content_id', $content->id)->where('locale', $locale)->value('slug');
    }

    private function pathOf(Content $content, string $locale = 'vi'): ?string
    {
        return DB::table('cms_slugs')->where('reference_type', 'content')->where('reference_id', $content->id)->where('locale', $locale)->value('full_path');
    }

    private function revision(Content $content): int
    {
        return $this->contents()->revisionOf((int) $content->id);
    }

    public function test_default_slug_is_generated_from_the_actual_title_only(): void
    {
        $post = $this->makePost(['title' => 'Top 10 quán cafe đẹp Quy Nhơn']);

        $this->assertSame('top-10-quan-cafe-dep-quy-nhon', $this->slugOf($post));
        // "/blog" is the configurable post base (Permalinks), not part of the slug.
        $this->assertSame('blog/top-10-quan-cafe-dep-quy-nhon', $this->pathOf($post));
    }

    public function test_title_edits_and_republishing_never_change_an_existing_slug(): void
    {
        $post = $this->makePost(['title' => 'Top 10 quán cafe đẹp Quy Nhơn']);

        $this->contents()->update($post, ['locale' => 'vi', 'title' => 'Top 12 quán cafe đẹp nhất Quy Nhơn'], $this->revision($post), ContentWriteContext::interactive());
        $this->contents()->update($post->refresh(), ['locale' => 'vi', 'status' => 'published'], $this->revision($post), ContentWriteContext::interactive());
        $this->contents()->update($post->refresh(), ['locale' => 'vi', 'title' => 'Top 15 quán cafe', 'status' => 'published'], $this->revision($post), ContentWriteContext::interactive());

        $this->assertSame('top-10-quan-cafe-dep-quy-nhon', $this->slugOf($post));
        $this->assertSame('blog/top-10-quan-cafe-dep-quy-nhon', $this->pathOf($post));
    }

    public function test_explicit_slug_is_normalised_on_create_and_replaced_only_when_given(): void
    {
        $post = $this->makePost(['title' => 'Bất kỳ tiêu đề', 'slug' => 'Quán Cà Phê Đẹp']);
        $this->assertSame('quan-ca-phe-dep', $this->slugOf($post));

        $this->contents()->update($post, ['locale' => 'vi', 'slug' => 'top-10-quan-cafe-dep-quy-nhon'], $this->revision($post), ContentWriteContext::interactive());
        $this->assertSame('top-10-quan-cafe-dep-quy-nhon', $this->slugOf($post));
        $this->assertSame('blog/top-10-quan-cafe-dep-quy-nhon', $this->pathOf($post));
        $this->assertSame(1, DB::table('cms_slugs')->where('reference_type', 'content')->where('reference_id', $post->id)->count());
    }

    public function test_a_plugin_sets_and_keeps_a_custom_slug_through_its_extension_context(): void
    {
        $plugin = $this->guardedPlugin('ca-alpha');
        $admin = $this->superAdmin();
        $this->actingAs($admin);

        $managed = $plugin->createManaged(['type' => 'post', 'status' => 'draft', 'locale' => 'vi',
            'title' => 'Top 1 quán cafe', 'slug' => 'quan-cafe-dep-quy-nhon'], $admin)->refresh();
        $this->assertSame('quan-cafe-dep-quy-nhon', $this->slugOf($managed));

        $plugin->update($managed, ['locale' => 'vi', 'title' => 'Top 10 quán cafe', 'status' => 'published'], $this->revision($managed), $admin);
        $this->assertSame('quan-cafe-dep-quy-nhon', $this->slugOf($managed));
    }

    public function test_a_live_collision_is_suffixed_and_other_locales_are_independent(): void
    {
        $first = $this->makePost(['title' => 'Quán cafe đẹp']);
        $second = $this->makePost(['title' => 'Khác', 'slug' => 'quan-cafe-dep']);
        $english = $this->makePost(['title' => 'Quan cafe dep', 'locale' => 'en']);

        $this->assertSame('quan-cafe-dep', $this->slugOf($first));
        $this->assertSame('quan-cafe-dep-2', $this->slugOf($second));
        $this->assertSame('quan-cafe-dep', $this->slugOf($english, 'en'));
    }

    public function test_a_slug_held_by_soft_deleted_content_is_suffixed_not_a_duplicate_key_error(): void
    {
        $deleted = $this->makePost(['title' => 'Quán cafe đẹp Quy Nhơn']);
        $this->contents()->delete($deleted, $this->revision($deleted), ContentWriteContext::interactive());
        $this->assertSoftDeleted('cms_contents', ['id' => $deleted->id]);

        // Derived from the title, and requested explicitly: both must succeed with a free slug.
        $byTitle = $this->makePost(['title' => 'Quán cafe đẹp Quy Nhơn']);
        $explicit = $this->makePost(['title' => 'X', 'slug' => 'quan-cafe-dep-quy-nhon']);

        $this->assertSame('quan-cafe-dep-quy-nhon-2', $this->slugOf($byTitle));
        $this->assertSame('quan-cafe-dep-quy-nhon-3', $this->slugOf($explicit));
        // The deleted content keeps its own translation row (retention unchanged).
        $this->assertSame('quan-cafe-dep-quy-nhon', $this->slugOf($deleted));

        // Renaming an existing post onto the deleted slug is suffixed the same way.
        $other = $this->makePost(['title' => 'Khác hẳn']);
        $this->contents()->update($other, ['locale' => 'vi', 'slug' => 'quan-cafe-dep-quy-nhon'], $this->revision($other), ContentWriteContext::interactive());
        $this->assertSame('quan-cafe-dep-quy-nhon-4', $this->slugOf($other));
    }

    public function test_admin_page_form_reusing_a_deleted_page_slug_succeeds_with_a_free_slug(): void
    {
        $this->actingAs($admin = $this->superAdmin());
        config(['cms.super_admin_emails' => [$admin->email]]);
        // theme.active is system-owned; seeded as .41.1 tests do.
        \Tests\Support\ProtectedSettingsFixture::set('theme.active', 'default');
        $deleted = $this->makePost(['type' => 'page', 'title' => 'Trang thử', 'slug' => 'trang-thu']);
        $this->contents()->delete($deleted, $this->revision($deleted), ContentWriteContext::interactive());

        Livewire::test(CreatePage::class)
            ->fillForm(['locale' => 'vi', 'title' => 'Trang thử', 'slug' => 'trang-thu', 'content' => '<p>x</p>', 'status' => 'draft'])
            ->call('create')
            ->assertHasNoErrors();

        $page = Content::query()->where('type', 'page')->latest('id')->firstOrFail();
        $this->assertNotSame($deleted->id, $page->id);
        $this->assertSame('trang-thu-2', $this->slugOf($page));
        $this->assertSame('trang-thu-2', $this->pathOf($page));
    }

    public function test_term_slugs_are_not_reserved_by_soft_deleted_content(): void
    {
        $deleted = $this->makePost(['title' => 'Ẩm thực']);
        $this->contents()->delete($deleted, $this->revision($deleted), ContentWriteContext::interactive());

        app('cms.taxonomy')->ensureCoreTaxonomies();
        $term = app('cms.taxonomy')->createTerm('category', ['locale' => 'vi', 'name' => 'Ẩm thực']);

        $this->assertSame('am-thuc', DB::table('cms_term_translations')->where('term_id', $term->id)->where('locale', 'vi')->value('slug'));
    }

    public function test_slug_changes_follow_content_authorization(): void
    {
        $post = $this->makePost(['title' => 'Bài của quản trị']);
        $author = $this->userWithRole('author');
        $this->actingAs($author);

        try {
            $this->contents()->update($post, ['locale' => 'vi', 'slug' => 'chiem-duong-dan'], $this->revision($post), ContentWriteContext::interactive());
            $this->fail('An author must not change the slug of another user\'s post.');
        } catch (ContentWriteException) {
        }

        $this->assertSame('bai-cua-quan-tri', $this->slugOf($post));
    }
}
