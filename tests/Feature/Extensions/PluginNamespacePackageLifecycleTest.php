<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Security\LifecycleActor;
use ZipArchive;

/**
 * Underscore view namespaces through the real package path: an underscore plugin installed from a ZIP, activated,
 * upgraded and reactivated keeps its `{slug}::` view namespace; a hyphenated plugin beside it keeps its own; a slug
 * outside the installer grammar is still refused at install. Lifecycle authorization is unchanged.
 */
final class PluginNamespacePackageLifecycleTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('zip')) {
            $this->markTestSkipped('The PHP zip extension is not available.');
        }

        $this->seed(CmsLanguageSeeder::class);
        $this->seedRbac();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-ns-h1-'.getmypid();
        File::deleteDirectory($this->root);
        File::ensureDirectoryExists($this->root.'/plugins');
        config(['cms.paths.plugins' => $this->root.'/plugins']);
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function pluginZip(string $slug, string $version, string $card): string
    {
        $path = $this->root.'/'.$slug.'-'.$version.'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($slug.'/plugin.json', (string) json_encode(['name' => 'NS '.$slug, 'slug' => $slug, 'version' => $version, 'author' => 'Test']));
        $zip->addFromString($slug.'/resources/views/public/card.blade.php', $card);
        $zip->close();

        return $path;
    }

    private function boot(): void
    {
        $ext = app('cms.extension');
        $ext->flushRegistry();
        $ext->bootActivePlugins();
    }

    public function test_an_underscore_plugin_installed_upgraded_and_reactivated_keeps_its_namespace(): void
    {
        $actor = TrustedLifecycle::actor();
        $installer = app('cms.extension_installer');

        $this->assertTrue($installer->installPluginFromZip($this->pluginZip('ns_under', '1.0.0', 'V1|{{ 1 + 1 }}'), false, $actor)->success);
        $this->assertTrue($installer->installPluginFromZip($this->pluginZip('ns-under', '1.0.0', 'HYPHEN|1'), false, $actor)->success);
        $this->assertDirectoryExists($this->root.'/plugins/ns_under', 'the folder is the slug as given');
        $this->assertDirectoryExists($this->root.'/plugins/ns-under');

        $this->assertTrue(app('cms.extension')->activatePlugin('ns_under', actor: $actor));
        $this->assertTrue(app('cms.extension')->activatePlugin('ns-under', actor: $actor));
        $this->boot();
        $this->assertSame('V1|2', view('ns_under::public.card')->render());
        $this->assertSame('HYPHEN|1', view('ns-under::public.card')->render());

        // Upgrade in place (overwrite): the existing contract requires deactivation first.
        $this->assertTrue(app('cms.extension')->deactivatePlugin('ns_under', actor: $actor));
        $update = $installer->installPluginFromZip($this->pluginZip('ns_under', '2.0.0', 'V2'), true, $actor);
        $this->assertTrue($update->success, $update->message.' '.implode(' | ', $update->errors));
        $this->assertTrue(app('cms.extension')->activatePlugin('ns_under', actor: $actor));
        $this->boot();
        // A new request starts with a fresh engine; in this process, forget the "compiled view is fresh" memo
        // (pre-existing engine behaviour, the same for hyphenated slugs).
        app('view.engine.resolver')->resolve('blade')->forgetCompiledOrNotExpired();
        $this->assertSame('V2', view('ns_under::public.card')->render());
        $this->assertSame('HYPHEN|1', view('ns-under::public.card')->render(), 'the hyphen twin is untouched');
        $this->assertSame(['ns-under', 'ns_under'], collect(app('cms.extension')->activePlugins())->pluck('slug')->sort()->values()->all(), 'identities unchanged');

        $this->assertTrue(app('cms.extension')->deactivatePlugin('ns_under', actor: $actor));
        $this->assertFalse(View::exists('ns_under::public.card'));
        $this->assertTrue(View::exists('ns-under::public.card'));

        $this->assertTrue(app('cms.extension')->activatePlugin('ns_under', actor: $actor));
        $this->boot();
        $this->assertSame('V2', view('ns_under::public.card')->render());
    }

    public static function refusedSlugs(): iterable
    {
        yield 'uppercase' => ['Ns_Upper'];
        yield 'leading underscore' => ['_ns'];
        yield 'dot' => ['ns.dot'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSlugs')]
    public function test_a_slug_outside_the_installer_grammar_is_still_refused_at_install(string $slug): void
    {
        $result = app('cms.extension_installer')->installPluginFromZip($this->pluginZip($slug, '1.0.0', 'X'), false, TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/'.$slug);
    }

    public function test_lifecycle_authorization_is_unchanged_for_an_underscore_plugin(): void
    {
        $editor = $this->userWithRole('editor');

        try {
            app('cms.extension_installer')->installPluginFromZip($this->pluginZip('ns_under', '1.0.0', 'X'), false, LifecycleActor::user($editor));
            $this->fail('a non-Super-Administrator installed a plugin');
        } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
            $this->assertSame('not_super_admin', $e->reasonCode());
        }
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/ns_under');
    }
}
