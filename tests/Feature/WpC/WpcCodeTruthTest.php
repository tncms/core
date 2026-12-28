<?php

declare(strict_types=1);

namespace Tests\Feature\WpC;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * P09 G3 WP-C code items: the hook catalogue states what the account views really pass (TD-DOC-016), and a
 * non-string manifest description never becomes "Array" or a conversion warning (TD-DOC-020).
 */
final class WpcCodeTruthTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/wpc-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/plugins');
        File::ensureDirectoryExists($this->root.'/themes');
        config(['cms.paths.plugins' => $this->root.'/plugins', 'cms.paths.themes' => $this->root.'/themes']);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_account_render_areas_are_catalogued_without_arguments_like_the_views_call_them(): void
    {
        $definitions = hook_definitions();

        foreach (['cms.account.before', 'cms.account.after', 'cms.account.sidebar.before', 'cms.account.sidebar.after', 'cms.account.navigation',
            'cms.account.dashboard.before', 'cms.account.dashboard.after', 'cms.account.profile.after', 'cms.account.security.after',
            'cms.account.preferences.after'] as $hook) {
            $this->assertArrayHasKey($hook, $definitions);
            $this->assertSame([], $definitions[$hook]->arguments, $hook);
            $views = File::allFiles(base_path('packages/thenguyen/cms-core/resources/views/account'));
            $called = false;
            foreach ($views as $view) {
                if (str_contains(File::get($view->getPathname()), "render_hook('".$hook."')")) {
                    $called = true;
                }
            }
            $this->assertTrue($called, "$hook is rendered with no argument");
        }

        $this->assertSame(['user' => 'mixed', 'context' => 'mixed'], array_map(static fn () => 'mixed', $definitions['cms.account.profile.updated']->arguments), 'mutation actions keep their arguments');
    }

    public function test_a_non_string_manifest_description_is_listed_as_empty_without_a_warning(): void
    {
        File::ensureDirectoryExists($this->root.'/themes/odd-theme/views');
        File::put($this->root.'/themes/odd-theme/theme.json', json_encode(['name' => 'Odd', 'slug' => 'odd-theme', 'version' => '1.0.0', 'author' => 'x', 'description' => ['en' => 'x']]));
        File::ensureDirectoryExists($this->root.'/plugins/odd-plugin');
        File::put($this->root.'/plugins/odd-plugin/plugin.json', json_encode(['name' => 'Odd', 'slug' => 'odd-plugin', 'version' => '1.0.0', 'author' => 'x', 'description' => ['en' => 'x']]));

        app('cms.extension')->flushRegistry();
        app('cms.theme')->flushRegistry();
        $themes = array_values(array_filter(app('cms.extension')->themes(), static fn ($t): bool => $t->slug === 'odd-theme'));
        $plugins = array_values(array_filter(app('cms.extension')->plugins(), static fn ($p): bool => $p->slug === 'odd-plugin'));

        $this->assertCount(1, $themes);
        $this->assertSame('', $themes[0]->description);
        $this->assertCount(1, $plugins);
        $this->assertSame('', $plugins[0]->description);
    }
}
