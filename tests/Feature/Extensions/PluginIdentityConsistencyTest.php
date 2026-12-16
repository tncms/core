<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\Support\TrustedLifecycle;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Exceptions\ExtensionInstallBusyException;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;
use TheNguyen\CMS\Support\PluginIdentity;
use ZipArchive;

/**
 * Extension identity: one slug contract across install, discovery, activation and boot.
 * - New installs are capped at 64 characters; an installed longer slug keeps working.
 * - Slugs whose PHP namespace `Plugins\{Studly}\` is the same (`ex-plug`, `ex_plug`, `explug`) cannot both
 *   use it: refused at install and activation, and a pre-existing pair boots only the first.
 *   Plugins that ship no PHP keep coexisting.
 * - A folder whose manifest slug is outside the grammar or differs from the folder is reported, never
 *   registered.
 */
final class PluginIdentityConsistencyTest extends TestCase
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
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-id-h1-'.getmypid();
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

    /** @param  bool  $php  ship src/Marker.php in the plugin's PHP namespace */
    private function zip(string $slug, bool $php, string $version = '1.0.0'): string
    {
        $path = $this->root.'/'.md5($slug.$version).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($slug.'/plugin.json', (string) json_encode(['name' => 'ID '.$slug, 'slug' => $slug, 'version' => $version, 'author' => 'Test']));
        $zip->addFromString($slug.'/resources/views/card.blade.php', $slug);
        if ($php) {
            $zip->addFromString($slug.'/src/Marker.php', $this->marker($slug));
        }
        $zip->close();

        return $path;
    }

    private function marker(string $slug): string
    {
        $ns = rtrim(PluginIdentity::phpNamespace($slug), '\\');

        return "<?php\nnamespace {$ns};\nfinal class Marker { public const SLUG = '{$slug}'; }\n";
    }

    /** A folder copied by hand (no installer). */
    private function place(string $folder, string $slug, bool $php): void
    {
        $dir = $this->root.'/plugins/'.$folder;
        File::ensureDirectoryExists($dir);
        File::put($dir.'/plugin.json', (string) json_encode(['name' => 'ID '.$slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Test']));
        if ($php) {
            File::ensureDirectoryExists($dir.'/src');
            File::put($dir.'/src/Marker.php', $this->marker($slug));
        }
        app('cms.extension')->flushRegistry();
    }

    private function install(string $slug, bool $php, bool $overwrite = false, string $version = '1.0.0'): \TheNguyen\CMS\Support\InstallResult
    {
        return app('cms.extension_installer')->installPluginFromZip($this->zip($slug, $php, $version), $overwrite, TrustedLifecycle::actor());
    }

    private function activate(string $slug): \TheNguyen\CMS\Support\PluginActivationResult
    {
        app('cms.extension')->flushRegistry();

        return app('cms.plugin_lifecycle')->activate($slug, TrustedLifecycle::actor());
    }

    /** @param  list<string>  $slugs  written straight to the registry setting, bypassing every lifecycle check */
    private function markActive(array $slugs): void
    {
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', $slugs, 'array');
        app('cms.extension')->flushRegistry();
    }

    /** A fresh extension registry and lifecycle, as a new request has (process-wide loaders are not reset). */
    private function newRequest(): void
    {
        foreach (['cms.extension', 'cms.plugin_lifecycle', 'cms.extension_installer', 'cms.plugin_dependencies'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
    }

    private function boot(): void
    {
        app('cms.extension')->flushRegistry();
        app('cms.extension')->bootActivePlugins();
    }

    /** @return list<string> */
    private function slugs(): array
    {
        app('cms.extension')->flushRegistry();

        return array_map(static fn ($p): string => $p->slug, app('cms.extension')->plugins());
    }

    /** @return list<string> staging, backup and residue folders the installer could leave behind */
    private function residue(): array
    {
        return array_values(array_filter(
            array_map('basename', File::directories($this->root.'/plugins')),
            static fn (string $d): bool => str_starts_with($d, '.'),
        ));
    }

    // --- length ----------------------------------------------------------------------------

    public function test_a_64_character_slug_installs_and_a_65_character_slug_is_refused_with_nothing_written(): void
    {
        $max = str_repeat('a', 62).'_b';
        $this->assertSame(64, strlen($max));
        $this->assertTrue($this->install($max, false)->success);

        $long = str_repeat('a', 63).'_b';
        $before = $this->residue();
        $result = $this->install($long, true);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('64', $result->message);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/'.$long, 'no partial installation');
        $this->assertSame($before, $this->residue());
        $this->assertFalse(class_exists(PluginIdentity::phpNamespace($long).'Marker'), 'no package code ran');
    }

    public function test_an_installed_slug_longer_than_64_keeps_working_and_can_be_updated_and_deleted(): void
    {
        $long = str_repeat('l', 70);
        $this->place($long, $long, false);

        $this->assertContains($long, $this->slugs(), 'still discovered');
        $this->assertTrue($this->activate($long)->success, 'still activates');
        $this->assertTrue(app('cms.extension')->deactivatePlugin($long, actor: TrustedLifecycle::actor()));
        $update = $this->install($long, false, overwrite: true, version: '2.0.0');
        $this->assertTrue($update->success, 'an existing long slug can be updated: '.$update->message);
        $this->assertTrue(app('cms.extension_installer')->deletePlugin($long, TrustedLifecycle::actor())->success, 'and deleted');
    }

    // --- derived PHP namespace -------------------------------------------------------------------

    public static function namespaceTwins(): iterable
    {
        yield 'underscore after hyphen' => ['ex-plug', 'ex_plug'];
        yield 'hyphen after underscore' => ['ex_plug', 'ex-plug'];
        yield 'no separator (class names are case-insensitive)' => ['ex-plug', 'explug'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namespaceTwins')]
    public function test_a_second_plugin_using_the_same_php_namespace_is_refused_at_install(string $first, string $second): void
    {
        $this->assertTrue($this->install($first, true)->success);

        $result = $this->install($second, true);

        $this->assertFalse($result->success);
        $this->assertStringContainsString($first, $result->message);
        $this->assertStringContainsString('Plugins\\', $result->message);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/'.$second);
        $this->assertSame([], $this->residue());
        $this->assertSame([$first], $this->slugs(), 'the installed plugin is untouched');
    }

    public function test_twins_that_ship_no_php_still_coexist(): void
    {
        $this->assertTrue($this->install('ex-plug', true)->success);
        $this->assertTrue($this->install('ex_plug', false)->success, 'a view-only twin uses no PHP namespace');
        $this->assertTrue($this->activate('ex-plug')->success);
        $this->assertTrue($this->activate('ex_plug')->success);
        app('cms.extension')->flushRegistry();
        $this->assertSame([], app('cms.extension')->bootPlan()->skipped);
    }

    public function test_activation_is_refused_while_a_php_namespace_twin_is_active_and_nothing_changes(): void
    {
        $this->place('ex-plug', 'ex-plug', true);
        $this->place('ex_plug', 'ex_plug', true);
        $this->place('unrelated', 'unrelated', true);

        $this->assertTrue($this->activate('ex-plug')->success);
        $result = $this->activate('ex_plug');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('ex-plug', $result->message);
        $this->assertFalse(app('cms.extension')->isPluginActiveCommitted('ex_plug'));
        $this->assertTrue(app('cms.extension')->isPluginActiveCommitted('ex-plug'));
        $this->assertTrue($this->activate('unrelated')->success, 'an unrelated plugin is unaffected');

        // The refusal is journaled as a failure that changed nothing.
        $rows = DB::table('cms_security_events')->where('action', 'plugin.activate')->orderBy('id')->get();
        $failed = $rows->where('outcome', 'failed')->values();
        $this->assertCount(1, $failed);
        $this->assertSame('no_change', $failed[0]->reason_code);
        $this->assertStringContainsString('ex_plug', json_encode($failed[0]));

        // Deactivating the twin frees the namespace, but not in this process: ex-plug's classes stay loaded.
        $this->assertTrue(app('cms.extension')->deactivatePlugin('ex-plug', actor: TrustedLifecycle::actor()));
        $sameProcess = $this->activate('ex_plug');
        $this->assertFalse($sameProcess->success);
        $this->assertStringContainsString('Retry in a new request', $sameProcess->message);

        $this->newRequest();
        $this->assertTrue($this->activate('ex_plug')->success, 'a new request may activate the twin');
        $this->newRequest();
        $this->assertFalse($this->activate('ex-plug')->success, 'and the refusal is symmetric');
    }

    public function test_an_activation_of_a_twin_waits_for_the_namespace_lock(): void
    {
        $this->place('ex-plug', 'ex-plug', true);

        $result = ExtensionInstallTransaction::exclusively($this->root.'/plugins', [PluginIdentity::phpNamespaceLock('ex_plug')], fn () => $this->activate('ex-plug'));

        $this->assertFalse($result->success, 'twins serialize on one namespace lock');
        $this->assertStringContainsString('in progress', (string) $result->error);
    }

    public function test_a_pre_existing_active_pair_boots_only_the_first_slug_and_reports_the_other(): void
    {
        $this->place('ex-plug', 'ex-plug', true);
        $this->place('ex_plug', 'ex_plug', true);
        $this->place('unrelated', 'unrelated', true);
        // The state a site could already be in before this release.
        $this->markActive(['ex-plug', 'ex_plug', 'unrelated']);

        $plan = app('cms.extension')->bootPlan();

        $this->assertSame(['ex-plug', 'unrelated'], array_map(static fn ($p): string => $p->slug, $plan->plugins));
        $this->assertSame(['ex_plug'], array_keys($plan->skipped));
        $this->assertSame('identity_conflict', $plan->skipped['ex_plug']->problems[0]->code);
        $this->assertTrue(app('cms.extension')->isPluginActive('ex_plug'), 'the configured state is not rewritten');
    }

    public function test_the_profile_field_namespace_cannot_be_shared_by_two_active_plugins(): void
    {
        // Profile-field keys fold "-" to "_": ex-plug and ex_plug would both own "ex_plug.*".
        // Both use PHP to register fields, so the namespace guard keeps them from being active together.
        $this->place('ex-plug', 'ex-plug', true);
        $this->place('ex_plug', 'ex_plug', true);
        $this->assertTrue($this->activate('ex_plug')->success);
        $this->assertFalse($this->activate('ex-plug')->success);
    }

    public function test_run_installation_is_refused_while_a_php_namespace_twin_is_active(): void
    {
        $this->place('ex-plug', 'ex-plug', true);
        $this->place('ex_plug', 'ex_plug', true);
        $this->assertTrue($this->activate('ex-plug')->success);

        $result = app('cms.plugin_lifecycle')->install('ex_plug', TrustedLifecycle::actor());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('ex-plug', $result->message);
    }

    public function test_a_twin_never_adds_a_second_loader_for_the_shared_namespace(): void
    {
        // Own slugs: spl autoloaders outlive a test, and other tests register loaders for Plugins\ExPlug\.
        $this->place('ld-twin', 'ld-twin', true);
        $this->place('ld_twin', 'ld_twin', true);
        File::put($this->root.'/plugins/ld_twin/src/OnlyInTwin.php', "<?php\nnamespace Plugins\LdTwin;\nfinal class OnlyInTwin {}\n");
        $this->assertTrue($this->activate('ld-twin')->success);
        $this->boot();

        $extensions = app('cms.extension');
        $twin = $extensions->findPlugin('ld_twin');
        $this->assertFalse($extensions->providerExists($twin, 'Plugins\LdTwin\OnlyInTwin'), 'the inactive twin\'s src/ is never loaded');
        $this->assertSame('ld-twin', \Plugins\LdTwin\Marker::SLUG, 'the namespace stays with the booted plugin');
    }

    public function test_purging_an_inactive_twin_never_runs_the_active_twins_uninstaller(): void
    {
        foreach (['ex-plug', 'ex_plug'] as $slug) {
            $this->place($slug, $slug, true);
            $manifest = json_decode((string) File::get($this->root."/plugins/{$slug}/plugin.json"), true);
            File::put($this->root."/plugins/{$slug}/plugin.json", (string) json_encode($manifest + ['uninstall' => 'Plugins\ExPlug\Uninstaller']));
            File::put($this->root."/plugins/{$slug}/src/Uninstaller.php", "<?php\nnamespace Plugins\ExPlug;\nfinal class Uninstaller implements \TheNguyen\CMS\Contracts\PluginUninstaller { public function uninstall(\TheNguyen\CMS\Support\Plugin \$p, bool \$purge): void { \Illuminate\Support\Facades\Cache::put('id-h1-purged-by', '{$slug}'); } }\n");
        }
        app('cms.extension')->flushRegistry();
        $this->assertTrue($this->activate('ex-plug')->success);
        $this->boot();

        $result = app('cms.plugin_lifecycle')->uninstall('ex_plug', true, TrustedLifecycle::actor());

        $this->assertFalse($result->success, 'the purge is refused');
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('id-h1-purged-by'), 'no uninstaller ran');
        $this->assertDirectoryExists($this->root.'/plugins/ex_plug');
        $this->assertTrue(app('cms.extension')->isPluginActiveCommitted('ex-plug'), 'the active twin is untouched');
    }

    public function test_an_install_of_a_twin_waits_for_the_namespace_lock(): void
    {
        $result = ExtensionInstallTransaction::exclusively($this->root.'/plugins', [PluginIdentity::phpNamespaceLock('ex_plug')], fn () => $this->install('ex-plug', true));

        $this->assertFalse($result->success);
        $this->assertStringContainsString('in progress', $result->message);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/ex-plug');
        $this->assertSame([], $this->residue());
        $this->assertTrue($this->install('ex-plug', true)->success, 'and installs once the lock is free');
    }

    // --- discovery ------------------------------------------------------------------------------

    public static function badDiscoveries(): iterable
    {
        yield 'uppercase slug' => ['upper', 'Upper', 'grammar'];
        yield 'dot in slug' => ['dotted', 'dot.ted', 'grammar'];
        yield 'traversal slug' => ['trav', '../trav', 'grammar'];
        yield 'folder differs from slug' => ['folder-a', 'slug-b', 'folder'];
        yield 'duplicate slug in another folder' => ['copy-of-good', 'good', 'folder'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badDiscoveries')]
    public function test_an_invalid_identity_is_reported_and_never_registered(string $folder, string $slug, string $why): void
    {
        $this->place('good', 'good', true);
        $this->place($folder, $slug, true);

        $this->assertSame(['good'], $this->slugs(), 'only the valid plugin is registered');
        $reported = collect(app('cms.extension')->invalidPlugins())->firstWhere('slug', $folder);
        $this->assertNotNull($reported, 'the invalid folder is visible as a diagnostic');
        $this->assertStringContainsString($why === 'grammar' ? 'grammar' : 'folder', $reported['reason']);
        if ($slug !== 'good') {
            $this->assertFalse($this->activate($slug)->success);
        }
        $this->assertTrue($this->activate('good')->success, 'a valid plugin is unaffected');
        $this->assertSame('good', basename(collect(app('cms.extension')->plugins())->firstWhere('slug', 'good')->path), 'registered from its own folder');
    }

    public function test_a_slug_with_a_trailing_newline_is_neither_installed_nor_discovered(): void
    {
        // The archive folder is a normal "nl"; only the manifest slug carries the newline. (An archive ENTRY name with a
        // newline leaves the staged package copy behind on Windows: a pre-existing installer leak, reported separately.)
        $path = $this->root.'/nl-newline.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('nl/plugin.json', (string) json_encode(['name' => 'ID nl', 'slug' => "nl\n", 'version' => '1.0.0', 'author' => 'Test']));
        $zip->close();
        $result = app('cms.extension_installer')->installPluginFromZip($path, false, TrustedLifecycle::actor());
        $this->assertFalse($result->success);
        $this->assertStringContainsString('invalid', $result->message);
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/nl');

        $this->place('nl', "nl\n", false);
        $this->assertNotContains("nl\n", $this->slugs());
        $this->assertNotNull(collect(app('cms.extension')->invalidPlugins())->firstWhere('slug', 'nl'));
    }

    public function test_a_folder_that_differs_only_in_case_follows_the_filesystem(): void
    {
        $this->place('Case-Dir', 'case-dir', false);

        // Windows folders are case-insensitive (findPlugin finds it); elsewhere the folder must be the slug.
        $this->assertSame(DIRECTORY_SEPARATOR === '\\', in_array('case-dir', $this->slugs(), true));
        $this->assertSame(DIRECTORY_SEPARATOR === '\\', $this->activate('case-dir')->success);
    }

    public function test_a_configured_active_plugin_that_is_no_longer_valid_is_logged_at_boot(): void
    {
        $this->place('Upper', 'Upper', true);
        $this->markActive(['Upper']);
        \Illuminate\Support\Facades\Log::spy();

        $this->boot();

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(static fn (string $m): bool => str_contains($m, '"Upper" was not booted'))->once();
    }

    public function test_an_invalid_identity_already_marked_active_does_not_boot(): void
    {
        $this->place('Upper', 'Upper', true);
        $this->place('good', 'good', true);
        $this->markActive(['Upper', 'good']);

        $this->assertSame(['good'], array_map(static fn ($p): string => $p->slug, app('cms.extension')->bootPlan()->plugins));
    }

    /** An installed plugin can still be updated while its PHP-namespace twin is installed but inactive. */
    public function test_an_installed_plugin_can_be_updated_while_its_twin_is_inactive(): void
    {
        $this->place('up-twin', 'up-twin', true);
        $this->place('up_twin', 'up_twin', true);

        // An update overwrites only an inactive plugin (pre-existing rule); its twin is installed and inactive too.
        $result = $this->install('up-twin', true, true, '1.0.1');

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertStringContainsString('1.0.1', (string) File::get($this->root.'/plugins/up-twin/plugin.json'));
        // A new twin stays refused, and so does an update while the other twin is active.
        $this->assertFalse($this->install('uptwin', true)->success);
        $this->markActive(['up_twin']);
        $refused = $this->install('up-twin', true, true, '1.0.2');
        $this->assertFalse($refused->success);
        $this->assertStringContainsString('PHP namespace', (string) $refused->message);
    }

    /** Lifecycle operations accept only a well-formed slug, never a case or path variant of one. */
    public function test_lifecycle_operations_refuse_a_slug_outside_the_grammar(): void
    {
        $this->place('casey', 'casey', true);

        foreach (['CASEY', 'Casey', '../plugins/casey', "casey\n"] as $slug) {
            $this->assertFalse($this->activate($slug)->success, $slug);
            $this->assertFalse(app('cms.plugin_lifecycle')->install($slug, TrustedLifecycle::actor())->success, $slug);
            $this->assertFalse(app('cms.plugin_lifecycle')->uninstall($slug, false, TrustedLifecycle::actor())->success, $slug);
        }
        $this->assertFalse(app('cms.extension')->isPluginActive('CASEY'));
        $this->assertSame([], array_values(array_filter((array) json_decode((string) DB::table('cms_settings')->where('group', 'extensions')->where('key', 'active_plugins')->value('value'), true))));
        $this->assertDirectoryExists($this->root.'/plugins/casey');
        $this->assertTrue($this->activate('casey')->success, 'the real slug still works');
    }

    public function test_lifecycle_authorization_is_checked_before_identity(): void
    {
        $this->place('ex-plug', 'ex-plug', true);

        try {
            app('cms.plugin_lifecycle')->activate('ex-plug', LifecycleActor::user($this->userWithRole('editor')));
            $this->fail('a non-Super-Administrator activated a plugin');
        } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
            $this->assertSame('not_super_admin', $e->reasonCode());
        }
        $this->assertFalse(app('cms.extension')->isPluginActiveCommitted('ex-plug'));
    }
}
