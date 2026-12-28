<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\CoreOwnedExtensions;
use TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;
use ZipArchive;

/**
 * P01-C C1/C3 themes: TC1/TC2/TC3/TC9 for themes, theme activation records, the probe,
 * inert inactive themes (T26), Core-owned `default` identity (NF-3, NAT-40..42) and the
 * no-"first discovered theme" fallback rule (§5.4).
 */
final class ThemeIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $made = [];

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-fi-theme-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->tmp);
        $GLOBALS['__fi_theme'] = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->made as $slug) {
            File::deleteDirectory(base_path('themes/'.$slug));
            File::deleteDirectory(public_path('themes/'.$slug));
        }
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function theme(string $prefix, string $version = '1.0.0', ?string $functions = null): string
    {
        $slug = $prefix.'-'.strtolower(Str::random(6));
        $dir = base_path('themes/'.$slug);
        foreach (['layouts/master', 'pages/page', 'posts/post', 'archives/index'] as $view) {
            File::ensureDirectoryExists(dirname($dir.'/views/'.$view));
            File::put($dir.'/views/'.$view.'.blade.php', strtoupper($slug).'-'.$view);
        }
        File::put($dir.'/theme.json', (string) json_encode(['name' => $slug, 'slug' => $slug, 'version' => $version, 'author' => 't']));
        if ($functions !== null) {
            File::put($dir.'/functions.php', $functions);
        }
        $this->made[] = $slug;
        app('cms.theme')->flushRegistry();

        return $slug;
    }

    private function themes(): \TheNguyen\CMS\Services\ThemeManager
    {
        settings()->clearCache();
        app('cms.theme')->flushRegistry();

        return app('cms.theme');
    }

    private function zipTheme(string $slug, ?string $as = null): string
    {
        $as ??= $slug;
        $dir = base_path('themes/'.$slug);
        $path = $this->tmp.'/'.$as.'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $content = (string) file_get_contents($file->getPathname());
            if ($rel === 'theme.json') {
                $content = (string) json_encode(['slug' => $as] + json_decode($content, true));
            }
            $zip->addFromString($as.'/'.$rel, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_theme_activation_writes_a_record_with_theme_active_and_the_theme_runs(): void
    {
        $slug = $this->theme('rec');
        $this->assertTrue(app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor()));

        $record = settings()->readCommitted('extensions.theme_activation_record');
        $this->assertSame($slug, $record['slug']);
        $this->assertSame('1.0.0', $record['version']);
        $this->assertSame($slug, $this->themes()->active()?->slug);
        $this->assertSame('active', $this->themes()->committedState());
    }

    public function test_a_committed_theme_whose_manifest_changed_does_not_run_and_never_falls_through_to_the_first_discovered_theme(): void
    {
        $slug = $this->theme('drift');
        $this->assertTrue(app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor()));
        $this->theme('aaa-first'); // would be "first discovered" alphabetically

        // Different version lands by file copy (TC9): Activation required.
        File::put(base_path('themes/'.$slug.'/theme.json'), (string) json_encode(['name' => $slug, 'slug' => $slug, 'version' => '2.0.0', 'author' => 't']));

        $themes = $this->themes();
        $this->assertSame('activation_required', $themes->committedState());
        // No release manifest in this tree: `default` is not a verified Core tree and the record
        // names the drifted theme, so no validated theme exists: frontend Core 503.
        $this->assertNull($themes->active());
        $this->get('/')->assertStatus(503);
    }

    public function test_t13_theme_reinstall_is_refused_while_the_committed_theme_folder_is_missing(): void
    {
        $slug = $this->theme('t13t');
        $zip = $this->zipTheme($slug);
        $this->assertTrue(app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor()));

        File::deleteDirectory(base_path('themes/'.$slug));
        $this->assertSame('missing', $this->themes()->committedState());

        $result = app('cms.extension_installer')->installThemeFromZip($zip, false, actor: \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('configured active but its files are missing', $result->message);
        $this->assertDirectoryDoesNotExist(base_path('themes/'.$slug));
    }

    public function test_the_default_theme_slug_is_reserved_against_zip_install_and_overwrite(): void
    {
        $slug = $this->theme('dflt');
        $zip = $this->zipTheme($slug, 'default');
        $before = hash_file('sha256', base_path('themes/default/theme.json'));

        foreach ([false, true] as $overwrite) {
            $result = app('cms.extension_installer')->installThemeFromZip($zip, $overwrite, actor: \Tests\Support\TrustedLifecycle::actor());
            $this->assertFalse($result->success);
            $this->assertStringContainsString('owned by TN CMS Core', $result->message);
        }

        $this->assertSame($before, hash_file('sha256', base_path('themes/default/theme.json')));
    }

    public function test_theme_probe_failure_taints_and_leaves_the_active_theme_unchanged(): void
    {
        $before = $this->themes()->activeSlug();
        $slug = $this->theme('probe', functions: "<?php\nthrow new \\RuntimeException('theme secret-detail');\n");

        try {
            app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor());
            $this->fail('A functions.php failure must taint, never be swallowed.');
        } catch (ExtensionBootstrapFailed $e) {
            $this->assertSame('theme:'.$slug, $e->source);
        }

        $this->assertTrue(ExtensionTaint::isTainted());
        $this->assertSame($before, settings()->readCommitted('theme.active'));
    }

    public function test_the_themes_page_never_executes_an_inactive_themes_functions_php(): void
    {
        $slug = $this->theme('inert', functions: "<?php\n\$GLOBALS['__fi_theme'][] = 'ran';\nreturn ['options' => ['sections' => []]];\n");

        app('cms.theme')->themeOptionsSchema($slug);
        app('cms.theme')->hasThemeOptions($slug);

        $this->assertSame([], $GLOBALS['__fi_theme']);
    }

    // ---- Core-owned identity (NF-3) ------------------------------------------------------------

    /** A fixture release manifest naming themes/default with the given file hashes. */
    private function coreOwned(?callable $mutate = null): CoreOwnedExtensions
    {
        $files = [];
        $root = base_path('themes/default');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $files['themes/default/'.str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = hash_file('sha256', $file->getPathname());
        }
        if ($mutate !== null) {
            $files = $mutate($files);
        }
        File::put($this->tmp.'/'.CoreOwnedExtensions::MANIFEST, (string) json_encode(['ownership' => ['replace_dirs' => ['themes/default', 'plugins/hello-world']], 'files' => $files]));

        return new CoreOwnedExtensions($this->tmp);
    }

    public function test_core_owned_exemption_holds_only_for_an_exact_manifest_match(): void
    {
        $path = base_path('themes/default');
        $this->assertTrue($this->coreOwned()->isVerifiedCoreTree('theme', 'default', $path));
        $this->assertTrue($this->coreOwned()->isReserved('plugin', 'hello-world'));

        // One changed digest, one missing entry (= an extra file on disk), no manifest: no exemption.
        $this->assertFalse($this->coreOwned(function (array $f): array {
            $f[array_key_first($f)] = str_repeat('0', 64);

            return $f;
        })->isVerifiedCoreTree('theme', 'default', $path));
        $this->assertFalse($this->coreOwned(function (array $f): array {
            array_pop($f);

            return $f;
        })->isVerifiedCoreTree('theme', 'default', $path));
        $this->assertFalse((new CoreOwnedExtensions($this->tmp.'/none'))->isVerifiedCoreTree('theme', 'default', $path));
        $this->assertTrue((new CoreOwnedExtensions($this->tmp.'/none'))->isReserved('theme', 'default'), '`default` stays reserved without a manifest');
    }

    public function test_a_verified_core_default_is_the_fallback_when_the_committed_theme_may_not_run(): void
    {
        $slug = $this->theme('fb');
        $this->assertTrue(app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor()));
        File::put(base_path('themes/'.$slug.'/theme.json'), (string) json_encode(['name' => $slug, 'slug' => $slug, 'version' => '9.0.0', 'author' => 't']));

        $this->app->instance('cms.core_owned_extensions', $this->coreOwned());
        $this->assertSame('default', $this->themes()->active()?->slug);

        $this->app->instance('cms.core_owned_extensions', $this->coreOwned(function (array $f): array {
            $f[array_key_first($f)] = str_repeat('0', 64);

            return $f;
        }));
        $this->assertNull($this->themes()->active(), 'a modified default loses the exemption');
    }
    public function test_a_tainted_process_never_renders_theme_error_views(): void
    {
        // NAT-20 (FrontendErrorResponder guard): a theme whose errors/404 view runs code must not be
        // rendered once the process is tainted; the Core self-contained view answers.
        $marker = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p01c-nat20-'.bin2hex(random_bytes(4));
        $slug = $this->theme('errview');
        File::ensureDirectoryExists(base_path('themes/'.$slug.'/views/errors'));
        File::put(base_path('themes/'.$slug.'/views/errors/404.blade.php'), "@php file_put_contents('".str_replace('\\', '/', $marker)."', 'ran'); @endphp THEME-404");
        $this->assertTrue(app('cms.theme')->activate($slug, \Tests\Support\TrustedLifecycle::actor()));
        app('cms.theme')->registerViews();

        $this->get('/p01c-no-such-page-'.bin2hex(random_bytes(3)))->assertNotFound()->assertSee('THEME-404'); // control: untainted
        @unlink($marker);

        ExtensionTaint::mark('plugin:x', 'boot', new \RuntimeException('x'));
        $r = $this->get('/p01c-no-such-page-'.bin2hex(random_bytes(3)));

        $this->assertSame(404, $r->getStatusCode());
        $this->assertStringNotContainsString('THEME-404', (string) $r->getContent());
        $this->assertFileDoesNotExist($marker);
    }
}
