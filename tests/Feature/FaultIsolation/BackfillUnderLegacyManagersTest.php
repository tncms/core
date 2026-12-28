<?php

declare(strict_types=1);

namespace Tests\Feature\FaultIsolation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\FaultIsolation\Concerns\FaultIsolationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Services\ExtensionManager;

/**
 * P09 G3 WP-B-R1 (P09-NEW-001): the activation-record backfill migration must run inside the
 * .43 packaged updater. That process loaded the .43 ExtensionManager / ThemeManager (and the
 * .43 ProtectedSettingGrant, whose owner list has no activation-record keys) before the new
 * files were promoted, and PHP never redeclares a loaded class. These tests run the real
 * migration against managers that expose ONLY the public API the .43 classes have (method
 * lists taken from release 9e2f5f02 = public 40d1b688), so any reliance on new methods of the
 * already-loaded classes fails exactly as it did in the real upgrade (WP-B gate P07-NEW-005).
 */
final class BackfillUnderLegacyManagersTest extends TestCase
{
    use FaultIsolationFixtures;
    use RefreshDatabase;

    /** Public methods of ExtensionManager at .43 (9e2f5f02). */
    private const EM_43 = ['activatePlugin', 'activeFilamentPages', 'activeFilamentResources', 'activePluginSlugs', 'activePlugins',
        'bootActivePlugins', 'bootPlan', 'deactivatePlugin', 'dependencySkippedPlugins', 'ensurePluginAutoload', 'extensionFrameworkReady',
        'findPlugin', 'flushRegistry', 'invalidPlugins', 'invalidThemes', 'isPluginActive', 'isPluginActiveCommitted', 'isPluginUnloadable',
        'markPluginActive', 'markPluginInactive', 'phpNamespaceLoadedByOther', 'pluginProviderWarnings', 'plugins', 'providerExists', 'themes'];

    /** Public methods of ThemeManager at .43 (9e2f5f02). */
    private const TM_43 = ['activate', 'active', 'activeDependentsOf', 'activeSlug', 'all', 'canDeactivate', 'committedActiveSlug', 'deactivate',
        'find', 'flushRegistry', 'hasThemeOptions', 'invalidThemes', 'manifest', 'publishAssets', 'registerViewNamespace', 'registerViews',
        'requiredViewsResolvable', 'resolveParentChain', 'themeAssetsPath', 'themeConfig', 'themeOptionsSchema', 'themePath', 'themeSystemReady',
        'viewNamespacePaths'];

    private object $realExtensions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPluginRoot();
        $GLOBALS['__fi'] = [];
        $this->realExtensions = app('cms.extension');
    }

    protected function tearDown(): void
    {
        $this->tearDownPluginRoot();
        parent::tearDown();
    }

    /**
     * Rebinds cms.extension / cms.theme to managers whose public API is exactly the .43 one: real
     * subclasses (so typed consumers keep working, as with the old classes in the real updater)
     * that throw for every public method added after .43.
     */
    private function asLegacyProcess(): void
    {
        $themes = new LegacyThemeManager43;
        app()->instance('cms.theme', $themes);
        app()->instance('cms.extension', new LegacyExtensionManager43($themes));
    }

    /** The emulation cannot drift: every public method added since .43 is overridden to throw. */
    public function test_the_legacy_emulation_covers_every_public_method_added_since_43(): void
    {
        foreach ([[ExtensionManager::class, LegacyExtensionManager43::class, self::EM_43], [\TheNguyen\CMS\Services\ThemeManager::class, LegacyThemeManager43::class, self::TM_43]] as [$real, $legacy, $allowed]) {
            foreach ((new \ReflectionClass($real))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isConstructor() || $m->isStatic() || in_array($m->getName(), $allowed, true) || $m->getDeclaringClass()->getName() !== $real) {
                    continue;
                }
                $this->assertSame($legacy, (new \ReflectionMethod($legacy, $m->getName()))->getDeclaringClass()->getName(), $real.'::'.$m->getName().' is not in .43 and must be blocked by '.$legacy);
            }
        }
    }

    private function migration(): object
    {
        return require base_path('packages/thenguyen/cms-core/database/migrations/2026_12_20_000001_backfill_extension_activation_records.php');
    }

    private function seedActive(array $slugs): void
    {
        (new \ReflectionMethod(\TheNguyen\CMS\Services\SettingsManager::class, 'write'))
            ->invoke(app('cms.settings'), 'extensions.active_plugins', $slugs, 'array', ['autoload' => true, 'is_public' => false]);
        settings()->clearCache();
    }

    public function test_the_backfill_migration_runs_when_only_the_43_manager_api_is_loaded(): void
    {
        $good = $this->uniqueSlug('lg-good');
        $pending = $this->uniqueSlug('lg-pend');
        $unmet = $this->uniqueSlug('lg-unmet');
        $noprov = $this->uniqueSlug('lg-noprov');
        $gone = $this->uniqueSlug('lg-gone');
        $this->codePlugin($good);
        $this->codePlugin($pending, ['migration' => 'pend']);
        $this->codePlugin($unmet, ['requires' => ['tncms' => '>=99.0.0']]);
        $this->codePlugin($noprov, ['missing_provider' => 1]);
        $this->seedActive([$good, $pending, $unmet, $noprov, $gone]);
        $this->freshExtensions();

        $this->asLegacyProcess();
        $this->migration()->up();

        settings()->clearCache();
        $records = settings()->readCommitted('extensions.activation_records', []);
        $this->assertArrayHasKey($good, $records);
        $this->assertSame('1.0.0', $records[$good]['version']);
        $this->assertSame(hash_file('sha256', $this->pluginsRoot.'/'.$good.'/plugin.json'), $records[$good]['manifest_sha256']);
        $this->assertStringStartsWith('backfill:', $records[$good]['operation_id']);
        foreach ([$pending, $unmet, $noprov, $gone] as $slug) {
            $this->assertArrayNotHasKey($slug, $records, $slug.' must stay Activation required (fail-closed)');
        }
        $this->assertSame([$good, $pending, $unmet, $noprov, $gone], settings()->readCommitted('extensions.active_plugins'), 'the active set is never changed by the backfill');

        // Fresh process (the new classes): the backfilled plugin is runnable, the others are not.
        app()->instance('cms.extension', $this->realExtensions);
        $states = $this->freshExtensions()->configuredActiveStates();
        $this->assertSame(ExtensionManager::STATE_ACTIVE, $states[$good]);
        $this->assertSame(ExtensionManager::STATE_ACTIVATION_REQUIRED, $states[$pending]);
        $this->assertSame(ExtensionManager::STATE_MISSING, $states[$gone]);
    }

    public function test_the_theme_record_is_backfilled_under_the_43_api(): void
    {
        $this->asLegacyProcess();
        $this->migration()->up();

        settings()->clearCache();
        $record = settings()->readCommitted('extensions.theme_activation_record');
        $this->assertIsArray($record, 'the committed (default) theme validates and gets a record');
        $this->assertSame('default', $record['slug']);
        $this->assertSame(hash_file('sha256', base_path('themes/default/theme.json')), $record['manifest_sha256']);
    }

    /**
     * Every class the backfill names must be loadable unchanged in the previous release's updater:
     * vendor classes (composer.lock unchanged), Core classes whose file is identical in .43, or classes
     * new in this release. Adding a reference forces a review of that rule.
     */
    public function test_the_backfill_names_only_classes_that_are_safe_in_the_previous_updater(): void
    {
        $allowed = [
            'Illuminate\Support\Facades\DB', 'Illuminate\Support\Facades\Schema', 'Illuminate\Support\Str',
            'TheNguyen\CMS\Models\Setting', 'TheNguyen\CMS\Security\SecurityInvariantViolation',
            'TheNguyen\CMS\Security\SerializedTransaction', 'TheNguyen\CMS\Security\SystemContext', 'TheNguyen\CMS\Support\Plugin',
            'Throwable', 'RuntimeException',
        ];
        $source = (string) file_get_contents(base_path('packages/thenguyen/cms-core/src/FaultIsolation/ActivationRecordBackfill.php'));
        $named = [];
        foreach (token_get_all($source) as $t) {
            if (is_array($t) && in_array($t[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $named[] = ltrim($t[1], '\\');
            }
        }
        $named = array_values(array_unique(array_filter($named, static fn (string $n): bool => $n !== 'TheNguyen\CMS\FaultIsolation')));
        sort($named);

        $this->assertNotEmpty($named);
        $this->assertSame([], array_values(array_diff($named, $allowed)), 'unreviewed class reference in the backfill');
        foreach (['ExtensionManager', 'ThemeManager', 'ProtectedSettingGrant', 'LifecycleJournal', 'LifecycleActor'] as $changed) {
            $this->assertDoesNotMatchRegularExpression('/\b'.$changed.'\b/', preg_replace('#/\*.*?\*/#s', '', $source), $changed.' changed since .43 and may be loaded in its old form');
        }
    }

    public function test_the_backfill_is_refused_outside_the_migration_context(): void
    {
        $this->expectException(\TheNguyen\CMS\Security\SecurityInvariantViolation::class);
        (new \TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill)->theme(\TheNguyen\CMS\Security\SystemContext::console('phpunit'));
    }

    public function test_the_migration_is_idempotent_and_keeps_existing_records(): void
    {
        $a = $this->uniqueSlug('lg-a');
        $b = $this->uniqueSlug('lg-b');
        $this->codePlugin($a);
        $this->codePlugin($b);
        $this->seedActive([$a]);
        $this->freshExtensions();
        $this->asLegacyProcess();

        $this->migration()->up();
        settings()->clearCache();
        $first = settings()->readCommitted('extensions.activation_records', []);
        $theme = settings()->readCommitted('extensions.theme_activation_record');

        // Second run (e.g. a retried upgrade): nothing rewritten, the existing record is kept byte for byte.
        $this->migration()->up();
        settings()->clearCache();
        $this->assertSame($first, settings()->readCommitted('extensions.activation_records', []));
        $this->assertSame($theme, settings()->readCommitted('extensions.theme_activation_record'));

        // A plugin added to the active set later is recorded; the earlier record is untouched.
        $this->seedActive([$a, $b]);
        $this->migration()->up();
        settings()->clearCache();
        $now = settings()->readCommitted('extensions.activation_records', []);
        $this->assertSame($first[$a], $now[$a]);
        $this->assertArrayHasKey($b, $now);
    }
}

/** ExtensionManager with exactly the .43 public API: methods added later throw as "undefined". */
final class LegacyExtensionManager43 extends ExtensionManager
{
    private static function absent(string $method): never
    {
        throw new \Error('Call to undefined method '.ExtensionManager::class.'::'.$method.'() (absent from the .43 class loaded in the updater process)');
    }

    public function isPluginActiveAndRecordedCommitted(string $slug): bool
    {
        self::absent(__FUNCTION__);
    }

    public function activationRecords(): array
    {
        self::absent(__FUNCTION__);
    }

    public function eligiblePlugins(): array
    {
        self::absent(__FUNCTION__);
    }

    public function ineligibilityOf(\TheNguyen\CMS\Support\Plugin $plugin, array $records): ?string
    {
        self::absent(__FUNCTION__);
    }

    public function configuredActiveStates(): array
    {
        self::absent(__FUNCTION__);
    }

    public function providerFileResolves(\TheNguyen\CMS\Support\Plugin $plugin, string $provider): bool
    {
        self::absent(__FUNCTION__);
    }

    public function backfillActivationRecords(\TheNguyen\CMS\Security\SystemContext $context): array
    {
        self::absent(__FUNCTION__);
    }

    public function probingPlugin(): ?\TheNguyen\CMS\Support\Plugin
    {
        self::absent(__FUNCTION__);
    }

    public function probePlugin(\TheNguyen\CMS\Support\Plugin $plugin): ?string
    {
        self::absent(__FUNCTION__);
    }

    public function refuseReservedRecoveryRoutes(): array
    {
        self::absent(__FUNCTION__);
    }
}

/** ThemeManager with exactly the .43 public API: methods added later throw as "undefined". */
final class LegacyThemeManager43 extends \TheNguyen\CMS\Services\ThemeManager
{
    private static function absent(string $method): never
    {
        throw new \Error('Call to undefined method '.\TheNguyen\CMS\Services\ThemeManager::class.'::'.$method.'() (absent from the .43 class loaded in the updater process)');
    }

    public function mayRun(\TheNguyen\CMS\Support\Theme $theme): bool
    {
        self::absent(__FUNCTION__);
    }

    public function activationRecord(): ?array
    {
        self::absent(__FUNCTION__);
    }

    public function committedState(): ?string
    {
        self::absent(__FUNCTION__);
    }

    public function backfillActivationRecord(\TheNguyen\CMS\Security\SystemContext $context): string
    {
        self::absent(__FUNCTION__);
    }

    public function fallbackToCoreDefault(\TheNguyen\CMS\Security\LifecycleActor $actor): bool
    {
        self::absent(__FUNCTION__);
    }

    public function validatesAtFileLevel(string $slug): bool
    {
        self::absent(__FUNCTION__);
    }
}
