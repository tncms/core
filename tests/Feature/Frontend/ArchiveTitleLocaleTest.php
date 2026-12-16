<?php

declare(strict_types=1);

namespace Tests\Feature\Frontend;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\Sitemap\Concerns\SitemapFixtures;
use Tests\Support\ContentFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Term;
use TheNguyen\CMS\Services\ThemeManager;

/**
 * The archive title Core gives the theme ($title: H1, breadcrumb, document title) is in the request's
 * locale: "Category: …" / "Tag: …" in English, "Danh mục: …" / "Thẻ: …" in Vietnamese. Covers the
 * /category and /tag routes and the term slug resolver.
 */
final class ArchiveTitleLocaleTest extends TestCase
{
    use RefreshDatabase;
    use SitemapFixtures;

    private string $theme = 'archive-title-probe';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSitemapSite(english: true);
        $dir = base_path('themes/'.$this->theme);
        foreach (['layouts', 'posts', 'archives', 'pages'] as $d) {
            File::ensureDirectoryExists($dir.'/views/'.$d);
        }
        File::put($dir.'/views/pages/page.blade.php', 'PAGE');
        File::put($dir.'/views/posts/post.blade.php', 'POST');
        File::put($dir.'/theme.json', (string) json_encode(['name' => $this->theme, 'slug' => $this->theme, 'version' => '1.0.0', 'author' => 't']));
        File::put($dir.'/views/layouts/master.blade.php', '@yield("content")');
        File::put($dir.'/views/archives/index.blade.php', 'TITLE[{{ $title }}]');
        $this->assertTrue(app(ThemeManager::class)->activate($this->theme, \Tests\Support\TrustedLifecycle::actor()));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('themes/'.$this->theme));
        File::deleteDirectory(public_path('themes/'.$this->theme));
        parent::tearDown();
    }

    private function term(string $taxonomy, string $vi, string $en): Term
    {
        $term = app('cms.taxonomy')->createTerm($taxonomy, ['locale' => 'vi', 'name' => $vi, 'slug' => Str::slug($vi)]);
        $term->translations()->create(['locale' => 'en', 'name' => $en, 'slug' => Str::slug($en)]);
        app('cms.content')->create([
            'type' => 'post', 'status' => 'published', 'locale' => 'vi', 'title' => 'Bai '.$vi, 'slug' => Str::slug('bai '.$vi),
            'content' => '<p>x</p>', 'published_at' => now()->subHour(), 'term_ids' => [$term->id],
        ], ContentFixtures::context());

        return $term;
    }

    private function title(string $url): string
    {
        app('cms.localization.current_resource')->clear();
        app('cms.seo')->reset();
        $html = (string) $this->get($url)->assertOk()->getContent();

        return preg_match('/TITLE\[(.*?)\]/su', html_entity_decode($html, ENT_QUOTES), $m) === 1 ? $m[1] : '(no title) '.substr($html, 0, 200);
    }

    public function test_category_and_tag_archive_titles_follow_the_request_locale(): void
    {
        $category = $this->term('category', 'Thuc an cho cho', 'Dog Food');
        $tag = $this->term('tag', 'Vui ve', 'Happy');

        foreach ([[$category, 'Danh mục: Thuc an cho cho', 'Category: Dog Food'], [$tag, 'Thẻ: Vui ve', 'Tag: Happy']] as [$term, $vi, $en]) {
            $this->assertSame($vi, $this->title((string) parse_url(term_url($term, 'vi'), PHP_URL_PATH)));
            $this->assertSame($en, $this->title((string) parse_url(term_url($term, 'en'), PHP_URL_PATH)));
        }
    }

    public function test_a_term_name_with_placeholder_text_is_shown_verbatim(): void
    {
        $term = $this->term('category', 'Ten :Name va :NAME', 'Name :Name and :NAME and :name');

        $this->assertSame('Danh mục: Ten :Name va :NAME', $this->title((string) parse_url(term_url($term, 'vi'), PHP_URL_PATH)));
        $this->assertSame('Category: Name :Name and :NAME and :name', $this->title((string) parse_url(term_url($term, 'en'), PHP_URL_PATH)));
    }
}
