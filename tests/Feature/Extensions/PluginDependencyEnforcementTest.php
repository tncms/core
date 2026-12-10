<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Extensions\Concerns\PluginDependencyFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Services\PluginDependencyResolver;
use TheNguyen\CMS\Support\CmsInfo;

/**
 * `requires` enforcement.
 *
 * Grammar under test (plugin.json):
 *   "requires": {"tncms": C, "php": C, "plugins": {slug: C}, "themes": {slug: C}}
 * where C is the ecosystem constraint grammar already used by manifests
 * ("^1.0", ">=1.0.0-beta.7.1.39") and by the update authority.
 */
final class PluginDependencyEnforcementTest extends TestCase
{
    use PluginDependencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__pdu_boot'] = [];
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    private function activate(string $slug): \TheNguyen\CMS\Support\PluginActivationResult
    {
        return app('cms.plugin_lifecycle')->activate($slug, \Tests\Support\TrustedLifecycle::actor());
    }

    private function resolver(): PluginDependencyResolver
    {
        return app('cms.plugin_dependencies');
    }

    // ---- Baseline compatibility ------------------------------------------------

    public function test_plugin_without_requires_activates_as_before(): void
    {
        $this->writePlugin('plain');

        $result = $this->activate('plain');

        $this->assertTrue($result->success, (string) $result->error);
        $this->assertTrue(app('cms.extension')->isPluginActive('plain'));
    }

    public function test_the_documented_caret_core_constraint_is_satisfied_by_the_running_core(): void
    {
        $this->writePlugin('caret', ['requires' => ['tncms' => '^1.0']]);
        $this->writePlugin('floor', ['requires' => ['tncms' => '>=1.0.0-beta.7.1.23', 'php' => '>=8.3']]);

        $this->assertTrue($this->activate('caret')->success);
        $this->assertTrue($this->activate('floor')->success);
    }

    // ---- Core / PHP --------------------------------------------------------------

    public function test_unsatisfied_core_constraint_blocks_activation(): void
    {
        $this->writePlugin('future', ['requires' => ['tncms' => '^99.0']]);

        $result = $this->activate('future');

        $this->assertFalse($result->success);
        $this->assertFalse(app('cms.extension')->isPluginActive('future'));
        $this->assertStringContainsString('tncms', (string) $result->error);
        $this->assertStringContainsString(CmsInfo::VERSION, (string) $result->error);
    }

    public function test_unsatisfied_php_constraint_blocks_activation(): void
    {
        $this->writePlugin('php-future', ['requires' => ['php' => '>=99.0']]);

        $result = $this->activate('php-future');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('php', (string) $result->error);
    }

    public function test_blocked_activation_does_not_run_the_database_install_or_lifecycle_hooks(): void
    {
        $this->writePlugin('blocked', ['requires' => ['plugins' => ['absent' => '*']]], [
            'database/migrations/2026_01_01_000000_create_blocked_table.php' => '<?php return new class extends \Illuminate\Database\Migrations\Migration { public function up(): void { \Illuminate\Support\Facades\Schema::create("pdu_blocked", fn ($t) => $t->id()); } };',
        ]);
        $fired = [];
        add_action('cms.plugin.before_activate', function () use (&$fired): void {
            $fired[] = 'before';
        });

        $this->assertFalse($this->activate('blocked')->success);
        $this->assertSame([], $fired);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('pdu_blocked'));
    }

    // ---- Plugin dependencies -----------------------------------------------------

    public function test_missing_required_plugin_blocks_activation(): void
    {
        $this->writePlugin('addon', ['requires' => ['plugins' => ['does-not-exist' => '*']]]);

        $result = $this->activate('addon');

        $this->assertFalse($result->success);
        $this->assertFalse(app('cms.extension')->isPluginActive('addon'));
        $this->assertStringContainsString('does-not-exist', (string) $result->error);
    }

    public function test_inactive_required_plugin_blocks_activation(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '^1.0']]]);

        $result = $this->activate('addon');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('base', (string) $result->error);
        $this->assertStringContainsString('not active', (string) $result->error);
    }

    public function test_satisfied_dependency_allows_activation(): void
    {
        $this->writePlugin('base', ['version' => '1.4.2']);
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '^1.2']]]);

        $this->assertTrue($this->activate('base')->success);
        $result = $this->activate('addon');

        $this->assertTrue($result->success, (string) $result->error);
    }

    public function test_exact_version_constraint(): void
    {
        $this->writePlugin('base', ['version' => '1.4.2']);
        $this->writePlugin('exact-ok', ['requires' => ['plugins' => ['base' => '1.4.2']]]);
        $this->writePlugin('exact-no', ['requires' => ['plugins' => ['base' => '=1.4.3']]]);
        $this->assertTrue($this->activate('base')->success);

        $this->assertTrue($this->activate('exact-ok')->success);
        $this->assertFalse($this->activate('exact-no')->success);
    }

    public function test_dependency_version_too_old_blocks_activation(): void
    {
        $this->writePlugin('base', ['version' => '0.4.0']);
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '^0.5']]]);
        $this->assertTrue($this->activate('base')->success);

        $result = $this->activate('addon');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('0.4.0', (string) $result->error);
    }

    public function test_dependency_version_too_new_blocks_activation(): void
    {
        $this->writePlugin('base', ['version' => '2.0.0']);
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '^1.0']]]);
        $this->assertTrue($this->activate('base')->success);

        $this->assertFalse($this->activate('addon')->success);
    }

    public function test_multiple_dependencies_all_satisfied(): void
    {
        $this->writePlugin('one');
        $this->writePlugin('two', ['version' => '2.1.0']);
        $this->writePlugin('addon', ['requires' => ['tncms' => '^1.0', 'plugins' => ['one' => '*', 'two' => '>=2.0 <3.0']]]);
        $this->activate('one');
        $this->activate('two');

        $this->assertTrue($this->activate('addon')->success);
    }

    public function test_one_of_multiple_dependencies_unsatisfied_blocks_and_is_named(): void
    {
        $this->writePlugin('one');
        $this->writePlugin('two', ['version' => '2.1.0']);
        $this->writePlugin('addon', ['requires' => ['plugins' => ['one' => '*', 'two' => '^3.0']]]);
        $this->activate('one');
        $this->activate('two');

        $result = $this->activate('addon');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('two', (string) $result->error);
        $this->assertStringNotContainsString('"one"', (string) $result->error);
    }

    public function test_theme_requirement_must_be_installed_and_match(): void
    {
        $this->writePlugin('needs-theme', ['requires' => ['themes' => ['no-such-theme' => '*']]]);
        $this->writePlugin('needs-default', ['requires' => ['themes' => ['default' => '*']]]);

        $this->assertFalse($this->activate('needs-theme')->success);
        $this->assertTrue($this->activate('needs-default')->success);
    }

    // ---- Malformed declarations fail closed --------------------------------------

    /** @return array<string, array{0: mixed}> */
    public static function malformedRequires(): array
    {
        return [
            'unsupported operator' => [['tncms' => '~>1.0']],
            'garbage constraint' => [['tncms' => 'latest']],
            'constraint not a string' => [['tncms' => 1]],
            'plugins as list' => [['plugins' => ['base']]],
            'plugins not an object' => [['plugins' => 'base']],
            'invalid dependency slug' => [['plugins' => ['../evil' => '*']]],
            'dependency constraint not a string' => [['plugins' => ['base' => ['^1.0']]]],
            'malformed dependency constraint' => [['plugins' => ['base' => '>>1']]],
            'unknown requirement key' => [['php_extensions' => ['intl']]],
            'requires not an object' => ['tncms ^1.0'],
        ];
    }

    #[DataProvider('malformedRequires')]
    public function test_malformed_requires_fails_closed(mixed $requires): void
    {
        $this->writePlugin('base');
        $this->activate('base');
        $this->writePlugin('broken', ['requires' => $requires]);

        $result = $this->activate('broken');

        $this->assertFalse($result->success, 'malformed requires must never be treated as satisfied');
        $this->assertNotSame('', (string) $result->error);
        $this->assertFalse(app('cms.extension')->isPluginActive('broken'));
    }

    public function test_self_dependency_is_rejected(): void
    {
        $this->writePlugin('narcissus', ['requires' => ['plugins' => ['narcissus' => '*']]]);

        $this->assertFalse($this->activate('narcissus')->success);
    }

    // ---- Cycles ------------------------------------------------------------------

    public function test_direct_cycle_is_detected_on_activation(): void
    {
        $this->writePlugin('alpha', ['requires' => ['plugins' => ['beta' => '*']]]);
        $this->writePlugin('beta', ['requires' => ['plugins' => ['alpha' => '*']]]);

        $result = $this->activate('alpha');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('cycle', strtolower((string) $result->error));
        $this->assertSame([], app('cms.extension')->activePluginSlugs());
    }

    public function test_multi_node_cycle_is_detected_without_recursion(): void
    {
        $this->writePlugin('alpha', ['requires' => ['plugins' => ['beta' => '*']]]);
        $this->writePlugin('beta', ['requires' => ['plugins' => ['gamma' => '*']]]);
        $this->writePlugin('gamma', ['requires' => ['plugins' => ['alpha' => '*']]]);

        foreach (['alpha', 'beta', 'gamma'] as $slug) {
            $result = $this->activate($slug);
            $this->assertFalse($result->success, $slug);
            $this->assertStringContainsString('cycle', strtolower((string) $result->error), $slug);
        }

        $this->assertSame([], app('cms.extension')->activePluginSlugs());
    }

    public function test_cycle_among_legacy_active_plugins_is_skipped_at_boot(): void
    {
        $this->writeBootablePlugin('alpha', ['requires' => ['plugins' => ['beta' => '*']]]);
        $this->writeBootablePlugin('beta', ['requires' => ['plugins' => ['alpha' => '*']]]);
        $this->writeBootablePlugin('gamma');
        $this->forceActive('alpha', 'beta', 'gamma');
        Log::spy();

        app('cms.extension')->bootActivePlugins();

        $this->assertSame(['gamma'], $GLOBALS['__pdu_boot']);
        $this->assertTrue(app('cms.extension')->isPluginUnloadable('alpha'));
        $this->assertTrue(app('cms.extension')->isPluginUnloadable('beta'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'alpha') && str_contains(strtolower($m), 'cycle'));
    }

    // ---- Boot order --------------------------------------------------------------

    public function test_dependencies_boot_before_dependents_and_unrelated_order_is_preserved(): void
    {
        // Slug order would be: a-addon, b-plain, m-plain, z-base. a-addon needs z-base.
        $this->writeBootablePlugin('z-base');
        $this->writeBootablePlugin('a-addon', ['requires' => ['plugins' => ['z-base' => '*']]]);
        $this->writeBootablePlugin('b-plain');
        $this->writeBootablePlugin('m-plain');
        $this->forceActive('m-plain', 'a-addon', 'z-base', 'b-plain');

        app('cms.extension')->bootActivePlugins();

        $order = $GLOBALS['__pdu_boot'];
        $this->assertLessThan(array_search('a-addon', $order, true), array_search('z-base', $order, true));
        // Unrelated plugins keep their relative (slug) order.
        $this->assertLessThan(array_search('m-plain', $order, true), array_search('b-plain', $order, true));
        $this->assertCount(4, $order);
    }

    public function test_boot_order_is_deterministic(): void
    {
        $this->writeBootablePlugin('c-addon', ['requires' => ['plugins' => ['b-mid' => '*']]]);
        $this->writeBootablePlugin('b-mid', ['requires' => ['plugins' => ['d-base' => '*']]]);
        $this->writeBootablePlugin('d-base');
        $this->writeBootablePlugin('a-plain');
        $this->forceActive('c-addon', 'a-plain', 'd-base', 'b-mid');

        $plan = $this->resolver()->bootPlan(app('cms.extension')->activePlugins());
        $again = $this->resolver()->bootPlan(array_reverse(app('cms.extension')->activePlugins()));

        $slugs = array_map(fn ($p) => $p->slug, $plan->plugins);
        $this->assertSame(['a-plain', 'd-base', 'b-mid', 'c-addon'], $slugs);
        $this->assertSame($slugs, array_map(fn ($p) => $p->slug, $again->plugins));
    }

    public function test_without_any_requires_boot_order_is_unchanged_slug_order(): void
    {
        foreach (['d', 'b', 'a', 'c'] as $s) {
            $this->writeBootablePlugin('p-'.$s);
        }
        $this->forceActive('p-d', 'p-b', 'p-a', 'p-c');

        app('cms.extension')->bootActivePlugins();

        $this->assertSame(['p-a', 'p-b', 'p-c', 'p-d'], $GLOBALS['__pdu_boot']);
    }

    // ---- Already-active plugins whose dependency broke ---------------------------

    public function test_active_plugin_with_missing_dependency_is_skipped_at_boot_and_reported(): void
    {
        $this->writeBootablePlugin('addon', ['requires' => ['plugins' => ['gone' => '*']]]);
        $this->writeBootablePlugin('other');
        $this->forceActive('addon', 'other');
        Log::spy();

        app('cms.extension')->bootActivePlugins();

        $this->assertSame(['other'], $GLOBALS['__pdu_boot']);
        $this->assertTrue(app('cms.extension')->isPluginActive('addon'), 'state is not rewritten at boot');
        $this->assertTrue(app('cms.extension')->isPluginUnloadable('addon'));
        $this->assertArrayHasKey('addon', app('cms.extension')->dependencySkippedPlugins());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'addon') && str_contains($m, 'gone'));
    }

    public function test_dependent_of_a_skipped_plugin_is_skipped_too(): void
    {
        $this->writeBootablePlugin('base', ['requires' => ['plugins' => ['gone' => '*']]]);
        $this->writeBootablePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->forceActive('base', 'addon');

        app('cms.extension')->bootActivePlugins();

        $this->assertSame([], $GLOBALS['__pdu_boot']);
        $this->assertTrue(app('cms.extension')->isPluginUnloadable('addon'));
    }

    /**
     * An upgrade must not silently switch off an already active plugin whose
     * declaration (not its plugin dependencies) is unmet or outside the grammar:
     * it keeps booting with a warning; only (re-)activation enforces it.
     */
    public function test_active_plugin_with_unmet_platform_or_unknown_requirement_still_boots_with_a_warning(): void
    {
        $this->writeBootablePlugin('legacy-core', ['requires' => ['tncms' => '>=1.0.0']]);
        $this->writeBootablePlugin('legacy-key', ['requires' => ['laravel' => '^12']]);
        $this->writeBootablePlugin('legacy-syntax', ['requires' => ['tncms' => '1.x']]);
        $this->forceActive('legacy-core', 'legacy-key', 'legacy-syntax');
        Log::spy();

        app('cms.extension')->bootActivePlugins();

        $this->assertSame(['legacy-core', 'legacy-key', 'legacy-syntax'], $GLOBALS['__pdu_boot']);
        $this->assertSame([], app('cms.extension')->dependencySkippedPlugins());
        $this->assertFalse(app('cms.extension')->isPluginUnloadable('legacy-key'));
        $this->assertSame(['legacy-core', 'legacy-key', 'legacy-syntax'], array_keys(app('cms.extension')->bootPlan()->warnings));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'legacy-key') && str_contains($m, 'laravel'));

        app('cms.plugin_lifecycle')->deactivate('legacy-key', \Tests\Support\TrustedLifecycle::actor());
        $this->assertFalse($this->activate('legacy-key')->success, 'activation still enforces it');
    }

    public function test_cycle_among_active_plugins_can_be_resolved_by_deactivation(): void
    {
        $this->writePlugin('alpha', ['requires' => ['plugins' => ['beta' => '*']]]);
        $this->writePlugin('beta', ['requires' => ['plugins' => ['alpha' => '*']]]);
        $this->forceActive('alpha', 'beta');

        $this->assertSame([], app('cms.plugin_lifecycle')->deactivationBlockers('alpha'));
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate('alpha', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertFalse(app('cms.extension')->isPluginActive('alpha'));
    }

    public function test_dependency_skipped_plugin_contributes_no_filament_classes(): void
    {
        $this->writePlugin('addon', [
            'requires' => ['plugins' => ['gone' => '*']],
            'filament' => ['pages' => ['Plugins\\Addon\\Filament\\AddonPage']],
        ], ['src/Filament/AddonPage.php' => '<?php namespace Plugins\Addon\Filament; final class AddonPage {}']);
        $this->forceActive('addon');

        $this->assertSame([], app('cms.extension')->activeFilamentPages());
    }

    // ---- Deactivation protection -------------------------------------------------

    public function test_deactivating_a_dependency_with_an_active_dependent_is_refused(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->activate('base');
        $this->activate('addon');
        $fired = [];
        add_action('cms.plugin.before_deactivate', function () use (&$fired): void {
            $fired[] = 'before';
        });

        $ok = app('cms.plugin_lifecycle')->deactivate('base', \Tests\Support\TrustedLifecycle::actor());

        $this->assertFalse($ok);
        $this->assertTrue(app('cms.extension')->isPluginActive('base'));
        $this->assertSame([], $fired, 'no lifecycle hook fires for a refused deactivation');
        $this->assertSame(['addon'], app('cms.plugin_lifecycle')->deactivationBlockers('base'));
        $this->assertFalse(app('cms.extension')->deactivatePlugin('base', \Tests\Support\TrustedLifecycle::actor()), 'the registry API refuses too');
    }

    public function test_dependency_can_be_deactivated_after_its_dependent(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->activate('base');
        $this->activate('addon');

        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate('addon', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.plugin_lifecycle')->deactivate('base', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertSame([], app('cms.extension')->activePluginSlugs());
    }

    public function test_deactivate_command_reports_active_dependents(): void
    {
        $this->writePlugin('base');
        $this->writePlugin('addon', ['requires' => ['plugins' => ['base' => '*']]]);
        $this->activate('base');
        $this->activate('addon');

        $code = Artisan::call('plugin:deactivate', ['slug' => 'base']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('addon', Artisan::output());
        $this->assertTrue(app('cms.extension')->isPluginActive('base'));
    }

    public function test_activate_command_reports_unmet_requirements(): void
    {
        $this->writePlugin('addon', ['requires' => ['plugins' => ['does-not-exist' => '*']]]);

        $code = Artisan::call('plugin:activate', ['slug' => 'addon']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('does-not-exist', Artisan::output());
    }

    // ---- ZIP install never activates; unmet requirements are reported -------------

    public function test_zip_install_reports_unmet_requirements_as_warnings_and_never_activates(): void
    {
        if (! extension_loaded('zip')) {
            $this->markTestSkipped('zip extension required');
        }

        $zip = $this->fixtureRoot.DIRECTORY_SEPARATOR.'addon.zip';
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::CREATE);
        $archive->addFromString('addon/plugin.json', (string) json_encode([
            'name' => 'Addon', 'slug' => 'addon', 'version' => '1.0.0', 'author' => 'Fixture',
            'requires' => ['tncms' => '^99.0', 'plugins' => ['does-not-exist' => '*']],
        ]));
        $archive->close();

        $result = extension_installer()->installPluginFromZip($zip, false, \Tests\Support\TrustedLifecycle::actor());

        $this->assertTrue($result->success, $result->message);
        $this->assertFalse(app('cms.extension')->isPluginActive('addon'));
        $joined = implode(' | ', $result->warnings);
        $this->assertStringContainsString('tncms', $joined);
        $this->assertStringContainsString('does-not-exist', $joined);
    }

    /**
     * Consumer shape reported by TN Cache: a paid add-on declaring
     * requires.plugins {"tn-cache": "^0.5"} must never run without its base.
     */
    public function test_paid_addon_shape_is_protected_end_to_end(): void
    {
        $this->writePlugin('tn-cache', ['version' => '0.5.2']);
        $this->writePlugin('tn-cache-commercial', ['requires' => ['tncms' => '^1.0', 'plugins' => ['tn-cache' => '^0.5']]]);

        $this->assertFalse($this->activate('tn-cache-commercial')->success, 'base installed but inactive');

        $this->assertTrue($this->activate('tn-cache')->success);
        $result = $this->activate('tn-cache-commercial');
        $this->assertTrue($result->success, (string) $result->error);

        $this->assertFalse(app('cms.plugin_lifecycle')->deactivate('tn-cache', \Tests\Support\TrustedLifecycle::actor()));
        $this->assertTrue(app('cms.extension')->isPluginActive('tn-cache'));
        $this->assertFalse(app('cms.plugin_lifecycle')->uninstall('tn-cache', false, \Tests\Support\TrustedLifecycle::actor())->success);
        $this->assertDirectoryExists($this->pluginsRoot.DIRECTORY_SEPARATOR.'tn-cache');
    }
}
