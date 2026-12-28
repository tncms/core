<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\FaultIsolation\Concerns\FaultIsolationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;
use TheNguyen\CMS\Services\ExtensionManager;

/**
 * P01-C C1: extension integrity and lifecycle (Fault Isolation contract §2–§5, T13 closure
 * TC1–TC8, C3 a, C8, D probe, NF-7i). Synthetic plugins only, isolated temp roots.
 */
final class ExtensionLifecycleIntegrityTest extends TestCase
{
    use FaultIsolationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__fi'] = [];
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    // ---- T13 (NAT-17) --------------------------------------------------------------------------

    public function test_t13_same_version_zip_reinstall_is_refused_while_configured_active_and_missing(): void
    {
        $slug = $this->uniqueSlug('t13a');
        $dir = $this->codePlugin($slug);
        $zip = $this->zipOfDirectory($dir, $slug);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);

        File::deleteDirectory($dir); // filesystem actor removes the folder; slug stays configured active
        $this->assertSame(ExtensionManager::STATE_MISSING, $this->freshExtensions()->configuredActiveStates()[$slug]);

        $result = app('cms.extension_installer')->installPluginFromZip($zip, false, actor: $this->actor());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('configured active but its files are missing', $result->message);
        $this->assertDirectoryDoesNotExist($dir);

        // Overwrite does not bypass it either.
        $this->assertFalse(app('cms.extension_installer')->installPluginFromZip($zip, true, actor: $this->actor())->success);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_t13_file_copy_of_a_different_version_runs_no_code_until_activation_runs_its_migrations(): void
    {
        $slug = $this->uniqueSlug('t13b');
        $dir = $this->codePlugin($slug, ['routes' => true]);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);

        // A different version lands by file copy (no lifecycle): new manifest + new migration.
        File::deleteDirectory($dir);
        $this->codePlugin($slug, ['version' => '2.0.0', 'routes' => true, 'migration' => 'v2']);
        $GLOBALS['__fi'] = [];

        $extensions = $this->freshExtensions();
        $this->assertSame(ExtensionManager::STATE_ACTIVATION_REQUIRED, $extensions->configuredActiveStates()[$slug]);
        $extensions->bootActivePlugins();
        $this->assertSame([], $this->ran($slug), 'an Upgrade-incomplete plugin runs no code');
        $this->assertTrue($extensions->isPluginUnloadable($slug));

        // Activation is not short-circuited as "already active": it runs the full lifecycle.
        $result = app('cms.plugin_lifecycle')->activate($slug, $this->actor());
        $this->assertTrue($result->success);
        $this->assertFalse($result->alreadyActive);
        $this->assertTrue(Schema::hasTable(str_replace('-', '_', $slug).'_v2'));
        $this->assertSame(ExtensionManager::STATE_ACTIVE, $this->freshExtensions()->configuredActiveStates()[$slug]);
    }

    public function test_t13_new_version_with_unmet_platform_requirement_never_boots_and_activation_refuses(): void
    {
        $slug = $this->uniqueSlug('t13c');
        $dir = $this->codePlugin($slug);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);

        File::deleteDirectory($dir);
        $this->codePlugin($slug, ['version' => '3.0.0', 'requires' => ['tncms' => '>=99.0.0']]);
        $GLOBALS['__fi'] = [];

        $extensions = $this->freshExtensions();
        $extensions->bootActivePlugins();
        $this->assertSame([], $this->ran($slug));

        $result = app('cms.plugin_lifecycle')->activate($slug, $this->actor());
        $this->assertFalse($result->success);
        $this->assertSame([], $this->ran($slug));
    }

    public function test_reconcile_deactivation_of_a_missing_plugin_clears_active_state_and_record(): void
    {
        $slug = $this->uniqueSlug('t17');
        $dir = $this->codePlugin($slug);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);
        $this->assertArrayHasKey($slug, settings()->readCommitted('extensions.activation_records'));

        File::deleteDirectory($dir);
        $this->freshExtensions();

        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate($slug, $this->actor()));
        $this->assertNotContains($slug, settings()->readCommitted('extensions.active_plugins', []));
        $this->assertArrayNotHasKey($slug, settings()->readCommitted('extensions.activation_records', []));
        $this->assertNotEmpty($this->journal('plugin.deactivate', $slug));
    }

    public function test_plugin_list_shows_configured_active_slugs_that_do_not_run(): void
    {
        $slug = $this->uniqueSlug('tc2');
        $dir = $this->codePlugin($slug);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);
        File::deleteDirectory($dir);
        $this->freshExtensions();

        Artisan::call('plugin:list');
        $out = Artisan::output();

        $this->assertStringContainsString($slug, $out);
        $this->assertStringContainsString('missing', $out);
    }

    // ---- missing / partial providers (NAT-18 b, e; T9, T10) ---------------------------------------

    public function test_a_plugin_whose_second_provider_file_is_missing_runs_no_provider_at_all(): void
    {
        $slug = $this->uniqueSlug('t10');
        $this->codePlugin($slug, ['providers' => 2, 'routes' => true]);
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', [$slug], 'array', ['autoload' => true]);
        File::delete($this->pluginsRoot.'/'.$slug.'/src/P2Provider.php');

        $extensions = $this->freshExtensions();
        $this->assertSame(ExtensionManager::STATE_PROVIDER_MISSING, $extensions->configuredActiveStates()[$slug]);
        $extensions->bootActivePlugins();

        $this->assertSame([], $this->ran($slug), 'never "provider 1 live"');
        $this->assertSame([], array_filter(app('router')->getRoutes()->getRoutes(), static fn ($r): bool => $r->uri() === $slug));
    }

    public function test_a_throwing_register_taints_the_process_and_is_never_skipped_and_continued(): void
    {
        $slug = $this->uniqueSlug('c3a');
        $this->codePlugin($slug, ['providers' => 2, 'register_throws' => true]);
        \Tests\Support\ProtectedSettingsFixture::set('extensions.active_plugins', [$slug], 'array', ['autoload' => true]);

        try {
            $this->freshExtensions()->bootActivePlugins();
            $this->fail('register() failure must propagate');
        } catch (ExtensionBootstrapFailed $e) {
            $this->assertSame('register', $e->stage);
            $this->assertStringNotContainsString('secret-detail', $e->getMessage());
        }

        $this->assertTrue(ExtensionTaint::isTainted());
        // The failing provider is the last one: nothing after it ran, and the process is tainted.
        $this->assertSame('register:2', last($this->ran($slug)));
    }

    public function test_a_tainted_failure_renders_only_the_core_503_without_detail_even_in_debug(): void
    {
        config(['app.debug' => true]);
        $e = ExtensionBootstrapFailed::during('plugin:x', 'boot', new \RuntimeException('secret-detail /var/www/path'));

        $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render(\Illuminate\Http\Request::create('/'), $e);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringNotContainsString('secret-detail', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    // ---- activation probe D and lifecycle hooks (T11, T19, NAT-23) ------------------------------

    public function test_probe_failure_leaves_the_plugin_inactive_without_record_and_journals_partial_boot_probe(): void
    {
        $slug = $this->uniqueSlug('probe');
        $this->codePlugin($slug, ['boot_throws' => true]);

        try {
            app('cms.plugin_lifecycle')->activate($slug, $this->actor());
            $this->fail('A probe failure must propagate (taint).');
        } catch (ExtensionBootstrapFailed $e) {
            $this->assertSame('boot_probe', $e->stage);
        }

        $this->assertNotContains($slug, settings()->readCommitted('extensions.active_plugins', []));
        $this->assertArrayNotHasKey($slug, (array) settings()->readCommitted('extensions.activation_records', []));
        $rows = $this->journal('plugin.activate', $slug);
        $last = end($rows);
        $this->assertSame('failed', $last->outcome);
        $this->assertSame('partial', $last->reason_code);
        $this->assertSame('boot_probe', json_decode((string) $last->after_state, true)['stage']);
    }

    public function test_probe_succeeds_after_this_request_froze_its_registries_and_leaves_no_registration_behind(): void
    {
        // An admin activation runs after RouteMatched froze the build-time registries and after the
        // route dictionary was composed. The probe must not fail on them, and must not leave the plugin's
        // registrations in the activating process (the next request boots it normally).
        $slug = $this->uniqueSlug('frozen');
        $studly = \Illuminate\Support\Str::studly($slug);
        $this->writePlugin($slug, ['providers' => ['Plugins\\'.$studly.'\\P1Provider']], ['src/P1Provider.php' => <<<PHP
<?php
namespace Plugins\\{$studly};
final class P1Provider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        \$this->app->make(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class)
            ->register(new \TheNguyen\CMS\Localization\Dictionary\Composition\PluginRouteDictionarySource('{$slug}', ['{$slug}-key' => ['en' => '{$slug}-en']]));
        \$GLOBALS['__fi']['{$slug}'][] = 'register';
    }
}
PHP]);
        app('cms.trusted_components')->freeze();
        app('cms.content.guards')->freeze();
        app('cms.localized_routes')->finalize();
        $registry = app(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class);
        app('cms.localization.dictionary'); // composes and locks the live registry

        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);

        $this->assertSame(['register'], $this->ran($slug), 'the probe ran the provider');
        $this->assertSame($registry, app(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class), 'live registry restored');
        $this->assertSame([], array_filter($registry->all(), static fn ($src) => $src->id() === 'plugin:'.$slug), 'no probe registration leaks');
    }

    public function test_after_activate_listener_failure_keeps_committed_state_journals_partial_and_taints(): void
    {
        $slug = $this->uniqueSlug('after');
        $this->codePlugin($slug);
        add_action('cms.plugin.after_activate', function (): void {
            throw new \RuntimeException('after hook');
        });

        try {
            app('cms.plugin_lifecycle')->activate($slug, $this->actor());
            $this->fail('after_activate failure must taint');
        } catch (ExtensionBootstrapFailed) {
        }

        $this->assertTrue(ExtensionTaint::isTainted());
        $this->assertContains($slug, settings()->readCommitted('extensions.active_plugins', []));
        $rows = $this->journal('plugin.activate', $slug);
        $last = end($rows);
        $this->assertSame('partial', $last->reason_code);
        $this->assertSame('lifecycle_hook', json_decode((string) $last->after_state, true)['stage']);
    }

    // ---- records (§5.1) and interrupted lifecycle (T13f) ----------------------------------------

    public function test_activation_record_commits_with_the_active_set_and_is_cleared_by_deactivation(): void
    {
        $slug = $this->uniqueSlug('rec');
        $this->codePlugin($slug);

        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);
        $record = settings()->readCommitted('extensions.activation_records')[$slug];
        $this->assertSame('1.0.0', $record['version']);
        $this->assertSame(hash_file('sha256', $this->pluginsRoot.'/'.$slug.'/plugin.json'), $record['manifest_sha256']);
        $this->assertNotSame('', $record['operation_id']);

        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate($slug, $this->actor()));
        $this->assertArrayNotHasKey($slug, settings()->readCommitted('extensions.activation_records', []));
    }

    public function test_an_interrupted_activation_without_record_is_not_eligible_and_is_listed_as_recovery_required(): void
    {
        $slug = $this->uniqueSlug('intr');
        $this->codePlugin($slug);
        // Crash after the active set was written but before an outcome: started row, no record.
        app(\TheNguyen\CMS\Security\LifecycleJournal::class)->begin($this->actor(), 'plugin.activate', $slug);
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$slug], 'array', ['autoload' => true, 'is_public' => false]);

        $extensions = $this->freshExtensions();
        $this->assertSame(ExtensionManager::STATE_ACTIVATION_REQUIRED, $extensions->configuredActiveStates()[$slug]);
        $extensions->bootActivePlugins();
        $this->assertSame([], $this->ran($slug));

        Artisan::call('plugin:list');
        $this->assertStringContainsString('Recovery required: plugin.activate on ['.$slug.']', Artisan::output());
    }

    // ---- verified backfill (§5.3, C8, NAT-22) ---------------------------------------------------

    public function test_backfill_records_only_verified_plugins_and_never_blesses_unverified_ones(): void
    {
        $good = $this->uniqueSlug('bf-good');
        $pending = $this->uniqueSlug('bf-pend');
        $unmet = $this->uniqueSlug('bf-unmet');
        $noprov = $this->uniqueSlug('bf-noprov');
        $gone = $this->uniqueSlug('bf-gone');
        $this->codePlugin($good);
        $this->codePlugin($pending, ['migration' => 'pend']);
        $this->codePlugin($unmet, ['requires' => ['tncms' => '>=99.0.0']]);
        $this->codePlugin($noprov, ['missing_provider' => 1]);
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))->invoke(app('cms.settings'), 'extensions.active_plugins', [$good, $pending, $unmet, $noprov, $gone], 'array', ['autoload' => true, 'is_public' => false]);
        $this->freshExtensions();

        $migration = require base_path('packages/thenguyen/cms-core/database/migrations/2026_12_20_000001_backfill_extension_activation_records.php');
        $migration->up();

        $records = settings()->readCommitted('extensions.activation_records', []);
        $this->assertArrayHasKey($good, $records);
        foreach ([$pending, $unmet, $noprov, $gone] as $slug) {
            $this->assertArrayNotHasKey($slug, $records, $slug.' must stay Activation required');
        }

        $states = $this->freshExtensions()->configuredActiveStates();
        $this->assertSame(ExtensionManager::STATE_ACTIVE, $states[$good]);
        $this->assertSame(ExtensionManager::STATE_ACTIVATION_REQUIRED, $states[$pending]);
        $this->assertSame(ExtensionManager::STATE_MISSING, $states[$gone]);
    }

    public function test_backfill_is_refused_outside_the_migration_context(): void
    {
        $this->expectException(\TheNguyen\CMS\Security\SecurityInvariantViolation::class);
        app('cms.extension')->backfillActivationRecords(\TheNguyen\CMS\Security\SystemContext::console('phpunit'));
    }

    // ---- protected keys (NAT-21) -----------------------------------------------------------------

    public function test_record_keys_are_refused_by_the_generic_settings_path(): void
    {
        foreach (['extensions.activation_records', 'extensions.theme_activation_record'] as $key) {
            try {
                settings()->set($key, ['x' => ['version' => '1']]);
                $this->fail($key.' must be system-owned');
            } catch (\TheNguyen\CMS\Security\Settings\ProtectedSettingException) {
            }
        }

        $this->assertTrue(true);
    }

    // ---- admin visibility and inert listing (TC2, T26-plugin analogue) ---------------------------

    public function test_installed_plugins_page_lists_a_missing_configured_active_plugin_and_never_includes_inactive_code(): void
    {
        $slug = $this->uniqueSlug('adm');
        $dir = $this->codePlugin($slug);
        $this->assertTrue(app('cms.plugin_lifecycle')->activate($slug, $this->actor())->success);
        File::deleteDirectory($dir);

        $inactive = $this->uniqueSlug('inert');
        $this->codePlugin($inactive);
        File::put($this->pluginsRoot.'/'.$inactive.'/src/P1Provider.php', "<?php\n\$GLOBALS['__fi']['{$inactive}'][] = 'included';\n");
        $this->freshExtensions();

        $rows = collect((new \App\Filament\Admin\Pages\InstalledPluginsPage)->getPlugins())->keyBy('slug');

        $this->assertSame('missing', $rows[$slug]['state']);
        $this->assertSame('inactive', $rows[$inactive]['state']);
        $this->assertSame([], $this->ran($inactive), 'listing never includes an inactive plugin\'s code');
    }
}
