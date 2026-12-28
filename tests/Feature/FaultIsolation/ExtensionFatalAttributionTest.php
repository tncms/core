<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Tests\Feature\FaultIsolation\Concerns\FaultIsolationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed;
use TheNguyen\CMS\FaultIsolation\ExtensionFatal;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;

/**
 * WP-A1 (P09 G3): which failures {@see ExtensionFatal} attributes to an extension, and that it never claims a Core
 * failure or a request-time error. The end-to-end behaviour is proven in a real child process by ExtensionFatalBootTest.
 */
final class ExtensionFatalAttributionTest extends TestCase
{
    use FaultIsolationFixtures;
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        config(['cms.paths.themes' => $this->fixtureRoot.DIRECTORY_SEPARATOR.'themes']);
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    private function fatal(string $file, string $message = 'Allowed memory size of 134217728 bytes exhausted'): FatalError
    {
        return new FatalError($message, 0, ['type' => E_ERROR, 'message' => $message, 'file' => $file, 'line' => 10]);
    }

    public function test_a_fatal_in_a_plugin_file_while_booting_is_attributed_to_that_plugin(): void
    {
        $file = $this->pluginsRoot.DIRECTORY_SEPARATOR.'acme-x'.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'P1Provider.php';

        $this->assertSame(['plugin:acme-x', 'fatal'], ExtensionFatal::attribute($this->fatal($file), true));
    }

    public function test_path_comparison_ignores_separator_style_and_on_windows_case(): void
    {
        $file = str_replace('\\', '/', $this->pluginsRoot).'/acme-y/src/P.php';
        $this->assertSame('plugin:acme-y', ExtensionFatal::sourceOfFile($file));

        if (DIRECTORY_SEPARATOR === '\\') {
            $this->assertSame('plugin:acme-y', ExtensionFatal::sourceOfFile(strtoupper($this->pluginsRoot).'\\acme-y\\src\\P.php'));
        }
    }

    public function test_an_empty_root_never_claims_core_files(): void
    {
        config(['cms.paths.plugins' => '', 'cms.paths.themes' => '']);

        $this->assertNull(ExtensionFatal::sourceOfFile(base_path('packages/thenguyen/cms-core/src/Services/ExtensionManager.php')));
    }

    public function test_a_plugin_folder_reached_through_a_junction_is_still_attributed(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows junction case; symlinks are covered by the same "as written" spelling.');
        }

        $target = $this->fixtureRoot.DIRECTORY_SEPARATOR.'elsewhere';
        mkdir($target.DIRECTORY_SEPARATOR.'src', 0o777, true);
        $link = $this->pluginsRoot.DIRECTORY_SEPARATOR.'acme-j';
        exec('cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg($target), $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        try {
            $this->assertSame('plugin:acme-j', ExtensionFatal::sourceOfFile($link.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'P1Provider.php'));
        } finally {
            @rmdir($link); // removes the junction only, never the target
        }
    }

    public function test_a_fatal_in_a_theme_file_while_booting_is_attributed_to_that_theme(): void
    {
        $file = $this->fixtureRoot.DIRECTORY_SEPARATOR.'themes'.DIRECTORY_SEPARATOR.'shiny'.DIRECTORY_SEPARATOR.'functions.php';

        $this->assertSame(['theme:shiny', 'fatal'], ExtensionFatal::attribute($this->fatal($file), true));
    }

    public function test_a_fatal_in_core_code_is_never_claimed_without_an_extension_frame(): void
    {
        $this->assertNull(ExtensionFatal::attribute($this->fatal(base_path('vendor/laravel/framework/src/Illuminate/Support/Str.php')), true));
        $this->assertNull(ExtensionFatal::attribute($this->fatal(base_path('packages/thenguyen/cms-core/src/Services/ExtensionManager.php')), true));
    }

    public function test_a_fatal_inside_a_core_marked_extension_stage_is_attributed_even_in_core_code_and_after_boot(): void
    {
        ExtensionTaint::enter('plugin:acme-z', 'boot_probe');

        try {
            $this->assertSame(['plugin:acme-z', 'boot_probe:fatal'], ExtensionFatal::attribute($this->fatal(base_path('vendor/x.php')), false));
        } finally {
            ExtensionTaint::leave();
        }

        $this->assertNull(ExtensionTaint::running());
    }

    public function test_a_request_time_fatal_or_throwable_from_a_plugin_file_is_left_to_the_framework(): void
    {
        $file = $this->pluginsRoot.DIRECTORY_SEPARATOR.'acme-r'.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Controller.php';

        $this->assertNull(ExtensionFatal::attribute($this->fatal($file), false), 'after boot, no frame: normal request error');
        $this->assertNull(ExtensionFatal::attribute(new \RuntimeException('x'), false));
    }

    public function test_a_throwable_raised_from_extension_code_during_the_framework_boot_is_attributed_by_its_origin(): void
    {
        $plugin = $this->pluginsRoot.DIRECTORY_SEPARATOR.'acme-b'.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'P1Provider.php';
        $e = new \RuntimeException('boom');
        $file = new \ReflectionProperty(\Exception::class, 'file');
        $file->setValue($e, $plugin);

        $this->assertSame(['plugin:acme-b', 'boot'], ExtensionFatal::attribute($e, true));
        $this->assertNull(ExtensionFatal::attribute(new \RuntimeException('core'), true), 'a Core-originated Throwable is not claimed');
    }

    public function test_the_handler_renders_an_attributed_fatal_as_the_core_503_without_detail_and_taints(): void
    {
        config(['app.debug' => true]);
        ExtensionTaint::enter('plugin:acme-h', 'register');

        try {
            $response = app(ExceptionHandler::class)->render(Request::create('/admin'), $this->fatal(base_path('vendor/x.php'), 'Allowed memory size secret-detail C:\\private\\path'));
        } finally {
            ExtensionTaint::leave();
        }

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringNotContainsString('secret-detail', (string) $response->getContent());
        $this->assertStringNotContainsString('private', (string) $response->getContent());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertTrue(ExtensionTaint::isTainted());
        $this->assertSame(['source' => 'plugin:acme-h', 'stage' => 'register:fatal', 'class' => FatalError::class], ExtensionTaint::failure());
    }

    public function test_an_unattributed_fatal_is_not_turned_into_a_taint(): void
    {
        $response = app(ExceptionHandler::class)->render(Request::create('/'), $this->fatal(base_path('vendor/x.php')));

        $this->assertFalse(ExtensionTaint::isTainted());
        $this->assertNotSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_frames_stay_balanced_when_a_plugin_register_throws(): void
    {
        $slug = $this->uniqueSlug('frm');
        $this->codePlugin($slug, ['register_throws' => true]);
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', [$slug], 'array', ['autoload' => true]);

        try {
            $this->freshExtensions()->bootActivePlugins();
            $this->fail('register() failure must propagate');
        } catch (ExtensionBootstrapFailed) {
        }

        $this->assertNull(ExtensionTaint::running(), 'leave() runs in finally');
    }
}
