<?php

declare(strict_types=1);

namespace Tests\Feature\Localization;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Feature\Sitemap\Concerns\SitemapFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Localization\SwitchTarget;
use TheNguyen\CMS\Models\Term;

/**
 * Each language_switcher() entry exposes the switch
 * target's own availability (`available`), taken from LocaleSwitchTargetService, so a theme can
 * tell a real translation from the legacy localized-home fallback. Every existing field keeps its
 * value and meaning; the fallback URL is unchanged.
 */
final class LanguageSwitcherAvailabilityTest extends TestCase
{
    use RefreshDatabase;
    use SitemapFixtures;

    private const LEGACY_KEYS = ['code', 'label', 'url', 'active', 'direction', 'flag'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSitemapSite(english: true);
    }

    private function resetContext(): void
    {
        app('cms.localization.current_resource')->clear();
    }

    /** @return array<string, array<string, mixed>> switcher entries by locale */
    private function switcher(): array
    {
        $out = [];
        foreach (language_switcher() as $entry) {
            $out[$entry['code']] = $entry;
        }

        return $out;
    }

    /** @return array<string, SwitchTarget> the service's own targets by locale */
    private function targets(): array
    {
        $out = [];
        $context = app('cms.localization.context_factory')->current();
        foreach (app('cms.localization.switch_targets')->targets($context) as $target) {
            $out[$target->locale] = $target;
        }

        return $out;
    }

    /** The helper mirrors the service: availability is the service's, legacy fields unchanged. */
    private function assertMirrorsService(): void
    {
        $targets = $this->targets();
        $entries = $this->switcher();
        $this->assertSame(array_keys($targets), array_keys($entries));

        $query = request()->getQueryString();
        foreach ($targets as $locale => $target) {
            $entry = $entries[$locale];
            // Legacy presentation rule: the current query string is appended to a query-free URL.
            $url = is_string($query) && $query !== '' && ! str_contains($target->url, '?') ? $target->url.'?'.$query : $target->url;
            $this->assertArrayHasKey('available', $entry, "{$locale}: availability is exposed");
            $this->assertSame($target->available, $entry['available'], "{$locale}: availability comes from the service");
            $this->assertSame(
                [$target->locale, $target->label, $url, $target->active, $target->direction, $target->flag],
                [$entry['code'], $entry['label'], $entry['url'], $entry['active'], $entry['direction'], $entry['flag']],
                "{$locale}: legacy fields unchanged",
            );
            $this->assertSame([...self::LEGACY_KEYS, 'available'], array_keys($entry), "{$locale}: additive key, legacy order kept");
        }
    }

    private function term(bool $english): Term
    {
        $term = app('cms.taxonomy')->createTerm('category', ['locale' => 'vi', 'name' => 'Du lich', 'slug' => 'du-lich']);
        if ($english) {
            $term->translations()->create(['locale' => 'en', 'name' => 'Travel', 'slug' => 'travel']);
        }

        return $term;
    }

    public function test_a_translated_post_is_available_in_both_locales(): void
    {
        $post = $this->smPost('Hai ngon ngu', english: true);
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));

        $this->assertMirrorsService();
        $entries = $this->switcher();
        $this->assertTrue($entries['vi']['available']);
        $this->assertTrue($entries['en']['available']);
        $this->assertSame(content_url($post, 'en'), parse_url($entries['en']['url'], PHP_URL_PATH));
    }

    public function test_a_post_without_the_target_translation_is_unavailable_and_keeps_the_home_fallback(): void
    {
        $post = $this->smPost('Chi tieng Viet', english: false);
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));

        $this->assertMirrorsService();
        $entries = $this->switcher();
        $this->assertTrue($entries['vi']['available']);
        $this->assertFalse($entries['en']['available'], 'en has no translation');
        $this->assertSame('/en', parse_url($entries['en']['url'], PHP_URL_PATH), 'legacy fallback URL (localized home) unchanged');
    }

    public function test_an_english_only_post_is_unavailable_in_vietnamese(): void
    {
        $post = app('cms.content')->create([
            'type' => 'post', 'status' => 'published', 'locale' => 'en',
            'title' => 'English only', 'slug' => Str::slug('English only'), 'content' => '<p>x</p>',
        ], \Tests\Support\ContentFixtures::context());
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));

        $this->assertMirrorsService();
        $entries = $this->switcher();
        $this->assertFalse($entries['vi']['available']);
        $this->assertTrue($entries['en']['available']);
    }

    public function test_terms_follow_the_same_rule(): void
    {
        foreach ([true, false] as $english) {
            $this->resetContext();
            $term = $english ? $this->term(true) : app('cms.taxonomy')->createTerm('category', ['locale' => 'vi', 'name' => 'Am nhac', 'slug' => 'am-nhac']);
            app('cms.localization.current_resource_publisher')->publishTerm($term, 'category');

            $this->assertMirrorsService();
            $this->assertSame($english, $this->switcher()['en']['available'], $english ? 'translated term' : 'term without en');
        }
    }

    public function test_home_and_resource_less_routes(): void
    {
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishHome();
        $this->assertMirrorsService();
        $this->assertTrue($this->switcher()['en']['available'], 'home exists in every locale');

        // A listing/custom route with no translatable resource: same-route switch, not a translation.
        $this->resetContext();
        $this->app->instance('request', Request::create('/some-listing?page=2'));
        $this->assertMirrorsService();
        $entries = $this->switcher();
        $this->assertFalse($entries['en']['available']);
        $this->assertStringContainsString('page=2', $entries['en']['url'], 'query string still preserved');
    }

    public function test_the_presentation_filter_receives_the_availability(): void
    {
        $post = $this->smPost('Loc', english: false);
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));
        $seen = [];
        add_filter('cms.language_switcher', static function (array $entries) use (&$seen): array {
            $seen = array_column($entries, 'available', 'code');

            return $entries;
        });

        language_switcher();

        $this->assertSame(['vi' => true, 'en' => false], $seen);
    }

    public function test_the_rendered_post_page_exposes_availability_to_the_theme(): void
    {
        $post = $this->smPost('Trang bai', english: false);
        $this->resetContext();
        $this->get(content_url($post, 'vi'))->assertOk();

        $entries = $this->switcher();
        $this->assertFalse($entries['en']['available']);
        $this->assertTrue($entries['vi']['available']);
    }

    public function test_the_active_locale_and_a_boolean_value_for_every_entry(): void
    {
        $post = $this->smPost('Dang xem', english: false);
        $this->resetContext();
        app('cms.language')->setCurrent('en');
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));

        $this->assertMirrorsService();
        $entries = $this->switcher();
        foreach ($entries as $entry) {
            $this->assertIsBool($entry['available']);
        }
        // Being the active locale does not make a missing translation available.
        $active = array_values(array_filter($entries, static fn (array $e): bool => $e['active']));
        $this->assertCount(1, $active);
        $this->assertSame('en', $active[0]['code']);
        $this->assertFalse($active[0]['available']);
        $this->assertTrue($entries['vi']['available']);
    }

    public function test_pages_follow_the_same_rule(): void
    {
        $both = $this->smPost('Trang hai ngu', english: true, type: 'page');
        $viOnly = $this->smPost('Trang mot ngu', english: false, type: 'page');

        foreach ([[$both, true], [$viOnly, false]] as [$page, $english]) {
            $this->resetContext();
            app('cms.localization.current_resource_publisher')->publishContent($page->fresh(['translations']));
            $this->assertMirrorsService();
            $this->assertSame($english, $this->switcher()['en']['available']);
        }
    }

    public function test_the_helper_adds_no_query_and_computes_nothing_itself(): void
    {
        $post = $this->smPost('Truy van', english: false);
        $this->resetContext();
        app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));
        $this->targets(); // warm caches

        $measure = static function (callable $fn): int {
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            $fn();
            $n = count(\Illuminate\Support\Facades\DB::getQueryLog());
            \Illuminate\Support\Facades\DB::disableQueryLog();

            return $n;
        };

        $this->assertSame($measure(fn () => $this->targets()), $measure(fn () => language_switcher()));
    }

    public function test_seo_alternates_list_exactly_the_available_switch_targets(): void
    {
        $cases = [$this->smPost('Song ngu SEO', english: true), $this->smPost('Don ngu SEO', english: false)];

        foreach ($cases as $post) {
            $this->resetContext();
            app('cms.seo')->reset();
            app('cms.localization.current_resource_publisher')->publishContent($post->fresh(['translations']));

            $available = array_keys(array_filter(array_column($this->switcher(), 'available', 'code')));
            $hreflang = array_values(array_diff(array_column(app('cms.seo')->alternates(), 'hreflang'), ['x-default']));
            $this->assertSame($available, $hreflang);
        }
    }
}
