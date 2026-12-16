<?php

declare(strict_types=1);

namespace Tests\Feature\PlatformSeams;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Tests\Feature\PlatformSeams\Concerns\PlatformSeamFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Support\PluginViewException;

/**
 * A plugin slug the installer accepts with an underscore
 * (`/^[a-z0-9][a-z0-9_-]*$/`, "lowercase letters, numbers, hyphens, or underscores") gets the same
 * theme-first `{slug}::` view namespace as a hyphenated slug. The slug is the namespace, unchanged: an
 * underscore slug and its hyphen twin stay two distinct namespaces.
 */
final class PluginViewNamespaceIdentityTest extends TestCase
{
    use PlatformSeamFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app('cms.language')->create(['code' => 'en', 'name' => 'English', 'is_default' => true, 'is_active' => true, 'sort_order' => 1]);
        $this->useSeamPluginsRoot();
    }

    protected function tearDown(): void
    {
        $this->tearDownSeamThemes();
        parent::tearDown();
    }

    /** A plugin with views and no provider: two of them never collide on a PHP class. */
    private function writeViewOnlyPlugin(string $slug): void
    {
        $dir = $this->seamRoot().DIRECTORY_SEPARATOR.$slug;
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/resources/views/public');
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'View '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Seam Tests']));
        File::put($dir.'/resources/views/public/card.blade.php', 'VIEW-ONLY|'.$slug);
    }

    public function test_an_underscore_slug_registers_and_renders_its_view_namespace(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-plain');
        $this->bootSeamPlugins('seam_under');

        $this->assertTrue(View::exists('seam_under::public.card'));
        $this->assertSame('PLUGIN-PAGE|seam_under|en|PLUGIN-CARD|seam_under', view('seam_under::public.page')->render());
        $this->assertNotSame([], app('cms.plugin_views')->paths('seam_under'));
    }

    public function test_an_underscore_slug_uses_the_public_helpers(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-helper', ['plugins/seam_under/public/card.blade.php' => 'THEME-CARD']);
        $this->bootSeamPlugins('seam_under');

        $this->assertSame('seam_under::public.card', cms_plugin_view('seam_under', 'public.card')->name());
        $this->assertSame('plugins/seam_under/public/card.blade.php', cms_plugin_view_override_path('seam_under', 'public.card'));
        $this->assertSame('theme', app('cms.plugin_views')->source('seam_under', 'public.card'));
    }

    public function test_the_theme_override_for_an_underscore_slug_is_its_own_directory(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-override', [
            'plugins/seam_under/public/card.blade.php' => 'UNDER-OVERRIDE',
            'plugins/seam-under/public/card.blade.php' => 'HYPHEN-DIR-MUST-NOT-APPLY',
        ]);
        $this->bootSeamPlugins('seam_under');

        $this->assertSame('PLUGIN-PAGE|seam_under|en|UNDER-OVERRIDE', view('seam_under::public.page')->render());
    }

    public function test_hyphen_and_underscore_twins_are_distinct_namespaces(): void
    {
        $this->writeViewOnlyPlugin('seam-pair');
        $this->writeViewOnlyPlugin('seam_pair');
        $this->makeSeamTheme('seam-ns-pair', [
            'plugins/seam-pair/public/card.blade.php' => 'OVERRIDE-HYPHEN',
        ]);
        $this->bootSeamPlugins('seam-pair', 'seam_pair');

        $this->assertSame('OVERRIDE-HYPHEN', view('seam-pair::public.card')->render());
        $this->assertSame('VIEW-ONLY|seam_pair', view('seam_pair::public.card')->render(), 'the hyphen twin\'s override never applies to the underscore slug');
        $this->assertSame('plugin', app('cms.plugin_views')->source('seam_pair', 'public.card'));

        app('cms.extension')->deactivatePlugin('seam-pair', actor: \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse(View::exists('seam-pair::public.card'));
        $this->assertTrue(View::exists('seam_pair::public.card'), 'deactivating one twin leaves the other');
    }

    public function test_twin_namespaces_never_share_a_directory(): void
    {
        $this->writeViewOnlyPlugin('seam-pair');
        $this->writeViewOnlyPlugin('seam_pair');
        $this->makeSeamTheme('seam-ns-paths', [
            'plugins/seam-pair/public/card.blade.php' => 'H',
            'plugins/seam_pair/public/card.blade.php' => 'U',
        ]);
        $this->bootSeamPlugins('seam-pair', 'seam_pair');

        $hyphen = array_map('realpath', app('cms.plugin_views')->paths('seam-pair'));
        $under = array_map('realpath', app('cms.plugin_views')->paths('seam_pair'));
        $this->assertCount(2, $hyphen);
        $this->assertCount(2, $under);
        $this->assertSame([], array_values(array_intersect($hyphen, $under)));
        $this->assertSame(['H', 'U'], [view('seam-pair::public.card')->render(), view('seam_pair::public.card')->render()]);
    }

    public function test_a_slug_outside_the_grammar_is_logged_and_its_activation_is_unchanged(): void
    {
        $long = str_repeat('a', 65);
        $this->writeViewOnlyPlugin($long);
        $this->makeSeamTheme('seam-ns-long');
        \Illuminate\Support\Facades\Log::spy();

        $this->bootSeamPlugins($long);

        $this->assertTrue(app('cms.extension')->isPluginActive($long), 'activation itself is unchanged');
        $this->assertFalse(View::exists($long.'::public.card'));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'outside the plugin slug grammar') && strlen($context['plugin']) <= 82)
            ->atLeast()->once();
    }

    public function test_a_filament_prefixed_underscore_slug_is_reserved(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-reserved');
        $this->bootSeamPlugins('seam_under');

        try {
            cms_plugin_view('filament_x', 'public.card');
            $this->fail('a filament-prefixed slug resolved');
        } catch (PluginViewException $e) {
            $this->assertSame('invalid_plugin', $e->reason);
        }
    }

    public function test_an_underscore_slug_follows_deactivation_and_reactivation(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-life', ['plugins/seam_under/public/card.blade.php' => 'LIFE-CARD']);
        $this->bootSeamPlugins('seam_under');
        $this->assertStringContainsString('LIFE-CARD', view('seam_under::public.page')->render());

        app('cms.extension')->deactivatePlugin('seam_under', actor: \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse(View::exists('seam_under::public.card'));
        $this->assertSame([], app('cms.plugin_views')->paths('seam_under'));
        try {
            cms_plugin_view('seam_under', 'public.card');
            $this->fail('an inactive plugin resolved');
        } catch (PluginViewException $e) {
            $this->assertSame('inactive_plugin', $e->reason);
        }

        $this->bootSeamPlugins('seam_under');
        $this->assertStringContainsString('LIFE-CARD', view('seam_under::public.page')->render());
    }

    public static function stillRefused(): iterable
    {
        yield 'uppercase' => ['Seam_Under', 'invalid_plugin'];
        yield 'leading underscore' => ['_seam', 'invalid_plugin'];
        yield 'leading hyphen' => ['-seam', 'invalid_plugin'];
        yield 'dot' => ['seam.under', 'invalid_plugin'];
        yield 'traversal' => ['../seam_under', 'invalid_plugin'];
        yield 'colon' => ['seam_under::x', 'invalid_plugin'];
        yield 'space' => ['seam under', 'invalid_plugin'];
        yield 'over 64' => [str_repeat('a', 65), 'invalid_plugin'];
        yield 'reserved' => ['theme', 'invalid_plugin'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stillRefused')]
    public function test_identifiers_outside_the_slug_grammar_are_still_refused(string $plugin, string $reason): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-refuse');
        $this->bootSeamPlugins('seam_under');

        try {
            cms_plugin_view($plugin, 'public.card');
            $this->fail('accepted '.$plugin);
        } catch (PluginViewException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_the_compiled_view_cache_works_for_an_underscore_slug(): void
    {
        $this->writeSeamPlugin('seam_under');
        $this->makeSeamTheme('seam-ns-cache');
        $this->bootSeamPlugins('seam_under');

        $this->artisan('view:cache')->assertSuccessful();
        $this->assertSame('PLUGIN-PAGE|seam_under|en|PLUGIN-CARD|seam_under', view('seam_under::public.page')->render());
        $this->artisan('view:clear')->assertSuccessful();
    }
}
