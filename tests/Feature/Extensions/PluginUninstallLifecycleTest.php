<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Support\Plugin;

/**
 * The plugin uninstall lifecycle.
 *
 *   refuse (active / active dependents / purge without a runnable cleanup)
 *   → cms.plugin.before_uninstall(plugin, purge_data)
 *   → plugin-owned uninstaller (manifest "uninstall", PluginUninstaller contract)
 *   → delete the plugin directory (+ its published assets)
 *   → cms.plugin.after_uninstall(plugin, purge_data)
 */
final class PluginUninstallLifecycleTest extends TestCase
{
    use PluginDependencyFixtures;
    use RefreshDatabase;

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__pdu_uninstall'] = [];
        $this->events = [];

        add_action('cms.plugin.before_uninstall', function (Plugin $plugin, bool $purge): void {
            $this->events[] = 'before:'.$plugin->slug.':'.($purge ? 'purge' : 'keep');
        }, 10, 2);
        add_action('cms.plugin.after_uninstall', function (Plugin $plugin, bool $purge): void {
            $this->events[] = 'after:'.$plugin->slug.':'.($purge ? 'purge' : 'keep').':'.(is_dir($plugin->path) ? 'present' : 'gone');
        }, 10, 2);
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    private function uninstall(string $slug, bool $purge = false): \TheNguyen\CMS\Support\PluginUninstallResult
    {
        return app('cms.plugin_lifecycle')->uninstall($slug, $purge, \Tests\Support\TrustedLifecycle::actor());
    }

    private function withUninstaller(string $slug, bool $throws = false, array $manifest = []): string
    {
        return $this->writePlugin($slug, array_merge(['uninstall' => 'Plugins\\'.$this->studly($slug).'\\Uninstaller'], $manifest), [
            'src/Uninstaller.php' => $this->uninstallerSource($slug, $throws),
        ]);
    }

    // ---- Catalogue -----------------------------------------------------------------

    public function test_uninstall_hooks_are_catalogued_and_upgrade_hooks_still_are_not(): void
    {
        $definitions = hook_definitions();

        foreach (['before_uninstall', 'after_uninstall'] as $event) {
            $this->assertArrayHasKey('cms.plugin.'.$event, $definitions);
            $this->assertArrayHasKey('plugin', $definitions['cms.plugin.'.$event]->arguments);
            $this->assertArrayHasKey('purge_data', $definitions['cms.plugin.'.$event]->arguments);
        }

        $this->assertArrayNotHasKey('cms.plugin.before_upgrade', $definitions);
        $this->assertArrayNotHasKey('cms.plugin.after_upgrade', $definitions);
    }

    // ---- Happy paths ------------------------------------------------------------------

    public function test_uninstall_without_a_handler_removes_files_and_fires_both_hooks(): void
    {
        $dir = $this->writePlugin('plain');

        $result = $this->uninstall('plain');

        $this->assertTrue($result->success, $result->message);
        $this->assertTrue($result->removed);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame(['before:plain:keep', 'after:plain:keep:gone'], $this->events);
    }

    public function test_uninstall_keep_data_runs_the_plugin_handler_with_purge_false(): void
    {
        $this->withUninstaller('keeper');

        $result = $this->uninstall('keeper');

        $this->assertTrue($result->success, $result->message);
        $this->assertFalse($result->purgedData);
        $this->assertSame([['keeper', false]], $GLOBALS['__pdu_uninstall']);
    }

    public function test_uninstall_purge_runs_the_plugin_handler_with_purge_true(): void
    {
        $dir = $this->withUninstaller('purger');

        $result = $this->uninstall('purger', purge: true);

        $this->assertTrue($result->success, $result->message);
        $this->assertTrue($result->purgedData);
        $this->assertSame([['purger', true]], $GLOBALS['__pdu_uninstall']);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame(['before:purger:purge', 'after:purger:purge:gone'], $this->events);
    }

    public function test_core_never_deletes_plugin_owned_data_itself(): void
    {
        \Illuminate\Support\Facades\Schema::create('pdu_owned', fn ($t) => $t->id());
        settings()->set('pdu_owned.flag', 'x');
        $this->writePlugin('owner');

        $this->assertTrue($this->uninstall('owner', purge: false)->success);

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('pdu_owned'));
        $this->assertSame('x', settings('pdu_owned.flag'));
    }

    public function test_published_assets_are_removed_with_the_plugin(): void
    {
        $this->writePlugin('assety');
        $assets = app('cms.plugin_asset_publisher')->destinationFor('assety');
        File::ensureDirectoryExists($assets);
        File::put($assets.DIRECTORY_SEPARATOR.'app.css', 'x');

        $this->assertTrue($this->uninstall('assety')->success);
        $this->assertDirectoryDoesNotExist($assets);
    }

    // ---- Refusals ----------------------------------------------------------------------

    public function test_active_plugin_must_be_deactivated_first(): void
    {
        $dir = $this->withUninstaller('live');
        app('cms.plugin_lifecycle')->activate('live', \Tests\Support\TrustedLifecycle::actor());

        $result = $this->uninstall('live');

        $this->assertFalse($result->success);
        $this->assertDirectoryExists($dir);
        $this->assertSame([], $GLOBALS['__pdu_uninstall']);
        $this->assertSame([], $this->events);
    }

    public function test_uninstall_is_refused_while_an_active_plugin_depends_on_it(): void
    {
        // Legacy state: the dependency was deactivated before A-1 existed.
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->forceActive('addon');

        $result = $this->uninstall('base');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('addon', $result->message);
        $this->assertDirectoryExists($this->pluginsRoot.DIRECTORY_SEPARATOR.'base');
        $this->assertSame([], $this->events);
    }

    public function test_inactive_dependents_do_not_block_uninstall_but_are_reported(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);

        $result = $this->uninstall('base');

        $this->assertTrue($result->success, $result->message);
        $this->assertStringContainsString('addon', implode(' ', $result->warnings));
    }

    public function test_not_installed_and_invalid_slugs_are_refused(): void
    {
        $this->assertFalse($this->uninstall('nothing-here')->success);
        $this->assertFalse($this->uninstall('../plugins')->success);
        $this->assertFalse($this->uninstall('')->success);
        $this->assertSame([], $this->events);
    }

    public function test_second_uninstall_is_a_clean_not_installed_failure(): void
    {
        $this->writePlugin('once');

        $this->assertTrue($this->uninstall('once')->success);
        $again = $this->uninstall('once');

        $this->assertFalse($again->success);
        $this->assertStringContainsString('not installed', $again->message);
    }

    // ---- Failure semantics before removal ----------------------------------------------

    public function test_purge_handler_failure_blocks_removal_keeps_files_and_taints(): void
    {
        // Fault Isolation §3.2: the uninstaller is plugin code. Its failure taints the process (never
        // caught and continued); nothing was removed, so the cleanup can be retried in a new process.
        $dir = $this->withUninstaller('fragile', throws: true);

        try {
            $this->uninstall('fragile', purge: true);
            $this->fail('An uninstaller failure must not be swallowed.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $e) {
            $this->assertSame('uninstaller', $e->stage);
        }

        $this->assertTrue(\TheNguyen\CMS\FaultIsolation\ExtensionTaint::isTainted());
        $this->assertDirectoryExists($dir);
        $this->assertSame(['before:fragile:purge'], $this->events, 'after_uninstall never fires when nothing was removed');
    }

    public function test_keep_data_handler_failure_still_removes_the_files_then_taints(): void
    {
        // A slug of its own: a class loaded by an earlier test cannot be reloaded from this plugin's src/.
        $dir = $this->withUninstaller('fragilekeep', throws: true);

        try {
            $this->uninstall('fragilekeep', purge: false);
            $this->fail('An uninstaller failure must not be swallowed.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed) {
        }

        $this->assertTrue(\TheNguyen\CMS\FaultIsolation\ExtensionTaint::isTainted());
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_throwing_before_hook_listener_aborts_the_uninstall_and_taints(): void
    {
        // Fault Isolation §3.2 (NF-7i): a lifecycle listener is extension code. A throwing
        // `before_*` listener aborts before any change and taints the process; never caught and continued.
        $dir = $this->writePlugin('plain');
        add_action('cms.plugin.before_uninstall', function (): void {
            throw new \RuntimeException('listener exploded');
        });

        try {
            $this->uninstall('plain');
            $this->fail('A throwing lifecycle listener must not be swallowed.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }

        $this->assertTrue(\TheNguyen\CMS\FaultIsolation\ExtensionTaint::isTainted());
        $this->assertDirectoryExists($dir);
    }

    public function test_handler_must_live_in_the_plugin_namespace_and_implement_the_contract(): void
    {
        // A manifest may not point Core at an arbitrary (Core) class.
        $dir = $this->writePlugin('sneaky', ['uninstall' => 'TheNguyen\\CMS\\Services\\ExtensionInstaller']);

        $purge = $this->uninstall('sneaky', purge: true);
        $this->assertFalse($purge->success, 'purge needs a valid plugin-owned handler');
        $this->assertDirectoryExists($dir);

        $keep = $this->uninstall('sneaky', purge: false);
        $this->assertTrue($keep->success, $keep->message);
        $this->assertNotSame([], $keep->warnings);
    }

    public function test_handler_class_of_another_plugin_sharing_the_namespace_is_refused(): void
    {
        // "twin_ns" and "twin-ns" both map to Plugins\TwinNs\.
        $owner = $this->writePlugin('twin_ns', ['uninstall' => 'Plugins\TwinNs\Uninstaller'], ['src/Uninstaller.php' => $this->uninstallerSource('twin_ns')]);
        require_once $owner.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Uninstaller.php';
        $dir = $this->writePlugin('twin-ns', ['uninstall' => 'Plugins\TwinNs\Uninstaller']);

        $result = $this->uninstall('twin-ns', purge: true);

        $this->assertFalse($result->success, 'a class served by another plugin never runs');
        $this->assertSame([], $GLOBALS['__pdu_uninstall']);
        $this->assertDirectoryExists($dir);
    }

    public function test_purge_without_a_declared_handler_is_refused(): void
    {
        $dir = $this->writePlugin('plain');

        $result = $this->uninstall('plain', purge: true);

        $this->assertFalse($result->success);
        $this->assertDirectoryExists($dir);
    }

    // ---- Broken plugins remain removable ----------------------------------------------

    public function test_plugin_with_an_invalid_manifest_can_be_removed(): void
    {
        $dir = $this->writePlugin('wrecked', raw: '{ this is not json');

        $result = $this->uninstall('wrecked');

        $this->assertTrue($result->success, $result->message);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame([], $this->events, 'no Plugin object exists to pass to hooks');
    }

    public function test_plugin_whose_handler_class_is_missing_can_still_be_removed_without_purge(): void
    {
        $dir = $this->writePlugin('halfgone', ['uninstall' => 'Plugins\\Halfgone\\Uninstaller']);

        $result = $this->uninstall('halfgone');

        $this->assertTrue($result->success, $result->message);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_plugin_with_php_syntax_errors_can_still_be_removed_without_purge(): void
    {
        $broken = "<?php\nnamespace Plugins\\Syntaxbroken;\nfinal class Uninstaller {\n";
        $dir = $this->writePlugin('syntaxbroken', [
            'uninstall' => 'Plugins\\Syntaxbroken\\Uninstaller',
            'providers' => ['Plugins\\Syntaxbroken\\ServiceProvider'],
        ], [
            'src/Uninstaller.php' => $broken,
            'src/ServiceProvider.php' => "<?php\nthis is not php(\n",
        ]);

        // Fault Isolation §3.2: loading the broken uninstaller is plugin code failing, so each attempt taints
        // its process (rethrown after the outcome is journaled); a purge keeps the files, a keep-data uninstall
        // still removes the broken plugin (the remedy).
        $this->assertTaints(fn () => $this->uninstall('syntaxbroken', purge: true));
        $this->assertDirectoryExists($dir);

        $this->assertTaints(fn () => $this->uninstall('syntaxbroken'));
        $this->assertDirectoryDoesNotExist($dir);
        $row = \Illuminate\Support\Facades\DB::table('cms_security_events')->where('action', 'plugin.delete')->orderByDesc('id')->first();
        $this->assertSame('succeeded', $row->outcome);
    }

    private function assertTaints(\Closure $run): void
    {
        try {
            $run();
            $this->fail('Plugin code failing during an uninstall must taint the process.');
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $e) {
            $this->assertSame('uninstaller', $e->stage);
        }

        $this->assertTrue(\TheNguyen\CMS\FaultIsolation\ExtensionTaint::isTainted());
        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::resetForTesting(); // the next attempt is a new process
    }

    public function test_plugin_with_unmet_requirements_can_still_be_removed(): void
    {
        $dir = $this->withUninstaller('orphan', manifest: ['requires' => ['plugins' => ['gone' => '*'], 'tncms' => '^99.0']]);

        $result = $this->uninstall('orphan', purge: true);

        $this->assertTrue($result->success, $result->message);
        $this->assertDirectoryDoesNotExist($dir);
    }

    // ---- Deletion failure after a successful cleanup ------------------------------------

    public function test_deletion_failure_after_cleanup_is_reported_deterministically(): void
    {
        $this->withUninstaller('stuck');
        $fs = new class extends \Illuminate\Filesystem\Filesystem
        {
            public function deleteDirectory($directory, $preserve = false)
            {
                return false;
            }
        };
        File::swap($fs);

        $result = $this->uninstall('stuck', purge: true);

        File::swap(new \Illuminate\Filesystem\Filesystem);
        $this->assertFalse($result->success);
        $this->assertFalse($result->removed);
        $this->assertTrue($result->purgedData, 'the cleanup ran and is reported as such');
        $this->assertSame(['before:stuck:purge'], $this->events);
        $this->assertDirectoryExists($this->pluginsRoot.DIRECTORY_SEPARATOR.'stuck');
    }

    // ---- Entry points --------------------------------------------------------------------

    public function test_installer_delete_plugin_goes_through_the_lifecycle(): void
    {
        $this->withUninstaller('legacy-api');

        $result = extension_installer()->deletePlugin('legacy-api', \Tests\Support\TrustedLifecycle::actor());

        $this->assertTrue($result->success, $result->message);
        $this->assertSame([['legacy-api', false]], $GLOBALS['__pdu_uninstall']);
        $this->assertSame(['before:legacy-api:keep', 'after:legacy-api:keep:gone'], $this->events);
    }

    public function test_installer_delete_plugin_honours_dependency_protection(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->forceActive('addon');

        $this->assertFalse(extension_installer()->deletePlugin('base', \Tests\Support\TrustedLifecycle::actor())->success);
    }

    public function test_uninstall_command_keep_and_purge(): void
    {
        $this->withUninstaller('cli-keep');
        $this->withUninstaller('cli-purge');

        $this->assertSame(0, Artisan::call('plugin:uninstall', ['slug' => 'cli-keep']));
        $this->assertSame(0, Artisan::call('plugin:uninstall', ['slug' => 'cli-purge', '--purge-data' => true]));

        $this->assertSame([['cli-keep', false], ['cli-purge', true]], $GLOBALS['__pdu_uninstall']);
    }

    public function test_uninstall_command_fails_with_reason(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->forceActive('addon');

        $this->assertSame(1, Artisan::call('plugin:uninstall', ['slug' => 'base']));
        $this->assertStringContainsString('addon', Artisan::output());
    }

    public function test_activate_and_deactivate_hooks_are_unchanged(): void
    {
        $this->writePlugin('cycle-me');
        $seen = [];
        foreach (['before_activate', 'after_activate', 'before_deactivate', 'after_deactivate'] as $e) {
            add_action('cms.plugin.'.$e, function (Plugin $p) use (&$seen, $e): void {
                $seen[] = $e.':'.$p->slug;
            });
        }

        $this->assertTrue(app('cms.plugin_lifecycle')->activate('cycle-me', \Tests\Support\TrustedLifecycle::actor())->success);
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate('cycle-me', \Tests\Support\TrustedLifecycle::actor()));

        $this->assertSame(['before_activate:cycle-me', 'after_activate:cycle-me', 'before_deactivate:cycle-me', 'after_deactivate:cycle-me'], $seen);
    }
}
