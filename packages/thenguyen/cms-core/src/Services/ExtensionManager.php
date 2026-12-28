<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Support\ExtensionDiscovery;
use TheNguyen\CMS\Support\Plugin;
use TheNguyen\CMS\Support\PluginBootPlan;
use TheNguyen\CMS\Support\PluginDependencyReport;
use TheNguyen\CMS\Support\PluginIdentity;
use TheNguyen\CMS\Support\Theme;

/**
 * Extension Framework Core (v0.9.8).
 *
 * The orchestration layer over TN CMS extensions — themes (delegated to the
 * existing ThemeManager) and plugins (discovered here). It provides plugin
 * discovery + manifest validation, the active-plugin registry (stored in
 * cms_settings under "extensions.active_plugins"), and safe booting of active
 * plugins (PSR-4 autoload, service providers, web routes, view namespace, and
 * migration discovery). A broken plugin is caught/logged/skipped and never
 * crashes the CMS. This is the foundation for the future Plugin Manager, Theme
 * Options, Marketplace and ZIP installer — none of which exist yet.
 *
 * Plugin namespace convention: a plugin's PHP classes live under
 * `Plugins\{StudlySlug}\` mapped to `plugins/{slug}/src/`.
 */
class ExtensionManager
{
    private const ACTIVE_PLUGINS_KEY = 'extensions.active_plugins';

    /** Fault Isolation §5.1: slug => activation record, committed with the active set. */
    private const RECORDS_KEY = 'extensions.activation_records';

    /**
     * Required plugin.json keys (non-empty strings).
     */
    private const REQUIRED_MANIFEST_KEYS = ['name', 'slug', 'version', 'author'];

    /**
     * Slugs whose PSR-4 autoloader has already been registered this request.
     *
     * @var array<string, true>
     */
    private array $autoloaded = [];

    /** @var array<string, string> PHP namespace key => the slug whose loader serves it this request */
    private array $autoloadedNamespaces = [];

    /**
     * Active plugins whose runtime could not be loaded by bootActivePlugins()
     * this request: registration threw, or a declared provider class does
     * not exist.
     *
     * @var array<string, true>
     */
    private array $unloadable = [];

    /**
     * Per-request registry memo for the plugins directory scan (valid +
     * invalid). The directory only changes on install/delete, so one scan per
     * request is enough; reset by {@see flushRegistry()}.
     *
     * @var array<int, \TheNguyen\CMS\Support\Plugin>|null
     */
    private ?array $pluginsCache = null;

    /** @var array<int, array<string, string>>|null */
    private ?array $invalidPluginsCache = null;

    /**
     * Per-request memo of the dependency boot plan over the active plugins.
     * Pure manifest/registry computation;
     * reset whenever the registry or the active set changes.
     */
    private ?PluginBootPlan $bootPlanCache = null;

    public function __construct(private readonly ThemeManager $themes) {}

    // ---------------------------------------------------------------------
    // Themes (delegated to ThemeManager)
    // ---------------------------------------------------------------------

    /**
     * @return array<int, Theme>
     */
    public function themes(): array
    {
        return $this->themes->all();
    }

    /**
     * @return array<int, array{slug: string, reason: string}>
     */
    public function invalidThemes(): array
    {
        return $this->themes->invalidThemes();
    }

    // ---------------------------------------------------------------------
    // Plugin discovery
    // ---------------------------------------------------------------------

    /**
     * All valid discovered plugins, ordered by slug.
     *
     * @return array<int, Plugin>
     */
    public function plugins(): array
    {
        if ($this->pluginsCache !== null) {
            return $this->pluginsCache;
        }

        $root = $this->pluginsRoot();

        if (! File::isDirectory($root)) {
            return $this->pluginsCache = [];
        }

        $plugins = [];

        foreach (File::directories($root) as $path) {
            if (ExtensionDiscovery::isIgnored(basename($path))) {
                continue;
            }

            $plugin = $this->buildFromPath($path);

            if ($plugin !== null) {
                $plugins[$plugin->slug] = $plugin;
            }
        }

        ksort($plugins);

        return $this->pluginsCache = array_values($plugins);
    }

    /**
     * Drop the per-request plugin registry memo. Call after any change to the
     * plugins directory (install / delete) so the next scan sees fresh state.
     */
    public function flushRegistry(): void
    {
        $this->pluginsCache = null;
        $this->invalidPluginsCache = null;
        $this->bootPlanCache = null;
    }

    public function findPlugin(string $slug): ?Plugin
    {
        // Only a well-formed slug names a plugin: a case or path variant of one (found on a case-insensitive
        // filesystem, or outside the plugins root) must not reach the lifecycle under a second identity.
        if ($slug === '' || ! PluginIdentity::isWellFormed($slug) || ExtensionDiscovery::isIgnored($slug)) {
            return null;
        }

        $path = $this->pluginsRoot().DIRECTORY_SEPARATOR.$slug;

        if (! File::isDirectory($path)) {
            return null;
        }

        return $this->buildFromPath($path);
    }

    /**
     * Plugin folders with a missing/invalid manifest (never crashes the system). `slug` is kept as before
     * (the folder, or the manifest slug for a missing-field error); `folder` and `manifest_slug` let a caller
     * match a configured-active slug against either.
     *
     * @return array<int, array{slug: string, reason: string, folder: string, manifest_slug: ?string}>
     */
    public function invalidPlugins(): array
    {
        if ($this->invalidPluginsCache !== null) {
            return $this->invalidPluginsCache;
        }

        $root = $this->pluginsRoot();

        if (! File::isDirectory($root)) {
            return $this->invalidPluginsCache = [];
        }

        $invalid = [];

        foreach (File::directories($root) as $path) {
            $dir = basename($path);

            if (ExtensionDiscovery::isIgnored($dir)) {
                continue;
            }

            $data = $this->readManifest($path);

            if ($data === null) {
                $invalid[] = ['slug' => $dir, 'reason' => $this->unreadableManifestReason($path), 'folder' => $dir, 'manifest_slug' => null];

                continue;
            }

            $missing = $this->manifestErrors($data);
            $manifestSlug = is_string($data['slug'] ?? null) && $data['slug'] !== '' ? $data['slug'] : null;

            if ($missing !== []) {
                $invalid[] = [
                    'slug' => $manifestSlug ?? $dir,
                    'reason' => 'Missing required field(s): '.implode(', ', $missing),
                    'folder' => $dir,
                    'manifest_slug' => $manifestSlug,
                ];

                continue;
            }

            $identityError = PluginIdentity::discoveryError($dir, (string) $data['slug']);

            if ($identityError !== null) {
                $invalid[] = ['slug' => $dir, 'reason' => $identityError, 'folder' => $dir, 'manifest_slug' => $manifestSlug];
            }
        }

        return $this->invalidPluginsCache = $invalid;
    }

    // ---------------------------------------------------------------------
    // Active plugin registry (cms_settings: extensions.active_plugins)
    // ---------------------------------------------------------------------

    /**
     * Raw active plugin slugs from settings (may include slugs whose folder was
     * since removed). Use activePlugins() for resolved, valid Plugin objects.
     *
     * @return array<int, string>
     */
    public function activePluginSlugs(): array
    {
        return self::normalizeSlugs(settings(self::ACTIVE_PLUGINS_KEY, []));
    }

    /**
     * The committed active state, for decisions taken
     * under an extension's operation lock (never the request's cached snapshot).
     */
    public function isPluginActiveCommitted(string $slug): bool
    {
        return in_array($slug, self::normalizeSlugs(settings()->readCommitted(self::ACTIVE_PLUGINS_KEY, [])), true);
    }

    /**
     * Committed active AND eligible to run by its record (Fault Isolation §4: the activation
     * short-circuit must not fire on a record mismatch). Active set and record are read at the
     * same consistency level (committed).
     */
    public function isPluginActiveAndRecordedCommitted(string $slug): bool
    {
        if (! $this->isPluginActiveCommitted($slug)) {
            return false;
        }

        $plugin = $this->findPlugin($slug);

        if ($plugin === null) {
            return false;
        }

        $records = self::normalizeRecords(settings()->readCommitted(self::RECORDS_KEY, []));

        return app('cms.core_owned_extensions')->isVerifiedCoreTree('plugin', $slug, $plugin->path)
            || \TheNguyen\CMS\FaultIsolation\ActivationRecord::matches($records[$slug] ?? null, $plugin->version, $plugin->path.DIRECTORY_SEPARATOR.'plugin.json');
    }

    /** @return list<string> */
    private static function normalizeSlugs(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $slugs = array_map(static fn ($v): string => is_string($v) ? $v : '', $value);

        return array_values(array_filter($slugs, static fn (string $s): bool => $s !== ''));
    }

    /**
     * Read-modify-write of the active plugin list AND the activation records under the
     * extension-state lock, on the committed values (never a pre-lock or cached snapshot), so
     * concurrent activations and deactivations cannot lose each other's update, and a record
     * never commits without its active-set change or vice versa (Fault Isolation §5.1).
     *
     * @param  \Closure(list<string>, array<string, array>): ?array{0: list<string>, 1: array<string, array>}  $mutate  null = no change
     */
    private function mutateActiveState(\Closure $mutate, ?LifecycleActor $actor = null): bool
    {
        return \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, function () use ($mutate, $actor): bool {
            // Check-at-use of a recovery actor, inside the transaction that commits the change.
            $actor?->atUse();
            $active = self::normalizeSlugs(settings()->readCommitted(self::ACTIVE_PLUGINS_KEY, []));
            $records = self::normalizeRecords(settings()->readCommitted(self::RECORDS_KEY, []));
            $next = $mutate($active, $records);

            if ($next === null) {
                return false;
            }

            if ($next[0] !== $active) {
                $this->storeActive($next[0]);
            }

            if ($next[1] !== $records) {
                $this->storeRecords($next[1]);
            }

            return true;
        });
    }

    /** @return array<string, array> */
    private static function normalizeRecords(mixed $value): array
    {
        return is_array($value) ? array_filter($value, static fn ($r, $k): bool => is_string($k) && is_array($r), ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * Activation records from the same settings snapshot as {@see activePluginSlugs()}
     * (Fault Isolation §5.1: active set and records are read at one consistency level).
     *
     * @return array<string, array>
     */
    public function activationRecords(): array
    {
        return self::normalizeRecords(settings(self::RECORDS_KEY, []));
    }

    /**
     * Valid, discovered plugins that are currently active.
     *
     * @return array<int, Plugin>
     */
    public function activePlugins(): array
    {
        $active = $this->activePluginSlugs();

        if ($active === []) {
            return [];
        }

        return array_values(array_filter(
            $this->plugins(),
            static fn (Plugin $p): bool => in_array($p->slug, $active, true),
        ));
    }

    public function isPluginActive(string $slug): bool
    {
        return in_array($slug, $this->activePluginSlugs(), true);
    }

    /**
     * The dependency boot plan over the active plugins: bootable plugins in
     * dependency order, and the skipped ones with their reasons.
     */
    public function bootPlan(): PluginBootPlan
    {
        return $this->bootPlanCache ??= $this->dependencies()->bootPlan($this->eligiblePlugins());
    }

    /**
     * Phase 2 eligibility (Fault Isolation §3.1): configured active ∩ discovered ∩ valid ∩
     * activation record matches (or a verified Core-owned tree) ∩ every declared provider
     * resolves to a file by PSR-4 path. Decided WITHOUT running or including extension code.
     * The dependency boot plan then applies to this set only, so a plugin that requires an
     * ineligible plugin is skipped too. Failure direction: ineligible, never eligible.
     *
     * @return array<int, Plugin>
     */
    public function eligiblePlugins(): array
    {
        // A recovery context computes E = ∅ before any extension code (§7.1).
        if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active()) {
            return [];
        }

        $records = $this->activationRecords();

        return array_values(array_filter(
            $this->activePlugins(),
            fn (Plugin $p): bool => $this->ineligibilityOf($p, $records) === null,
        ));
    }

    /**
     * Why an active, discovered plugin may not run code, or null when it may.
     *
     * @param  array<string, array>  $records
     */
    public function ineligibilityOf(Plugin $plugin, array $records): ?string
    {
        $coreTree = app('cms.core_owned_extensions')->isVerifiedCoreTree('plugin', $plugin->slug, $plugin->path);

        if (! $coreTree && ! \TheNguyen\CMS\FaultIsolation\ActivationRecord::matches($records[$plugin->slug] ?? null, $plugin->version, $plugin->path.DIRECTORY_SEPARATOR.'plugin.json')) {
            return self::STATE_ACTIVATION_REQUIRED;
        }

        foreach ($plugin->providers as $provider) {
            if (! $this->providerFileResolves($plugin, $provider)) {
                return self::STATE_PROVIDER_MISSING;
            }
        }

        return null;
    }

    /** State names shown by plugin:list, the admin and recovery diagnostics. */
    public const STATE_ACTIVE = 'active';

    public const STATE_MISSING = 'missing';

    public const STATE_INVALID = 'invalid';

    public const STATE_ACTIVATION_REQUIRED = 'activation_required';

    public const STATE_PROVIDER_MISSING = 'provider_missing';

    public const STATE_DEPENDENCY_SKIPPED = 'dependency_skipped';

    /**
     * Derived state of every configured-active slug (Fault Isolation §2): Active, or one of
     * the configured-active-but-ineligible states (Missing, Invalid, Activation required =
     * Upgrade incomplete, Provider missing, Dependency skipped). Read-only; never runs code.
     *
     * @return array<string, string> slug => state
     */
    public function configuredActiveStates(): array
    {
        $records = $this->activationRecords();
        $discovered = [];
        foreach ($this->plugins() as $plugin) {
            $discovered[$plugin->slug] = $plugin;
        }
        $invalid = $this->invalidSlugSet();
        $plan = $this->bootPlan();
        $out = [];

        foreach ($this->activePluginSlugs() as $slug) {
            $plugin = $discovered[$slug] ?? null;
            $out[$slug] = match (true) {
                $plugin === null => isset($invalid[$this->folderKey($slug)]) ? self::STATE_INVALID : self::STATE_MISSING,
                ($reason = $this->ineligibilityOf($plugin, $records)) !== null => $reason,
                isset($plan->skipped[$slug]) => self::STATE_DEPENDENCY_SKIPPED,
                default => self::STATE_ACTIVE,
            };
        }

        return $out;
    }

    /**
     * Every name an invalid folder can be configured under: its folder and its manifest slug (TD-CORE-021).
     * A slug matching both an invalid folder and a missing one reads `invalid`; neither runs code.
     *
     * @return array<string, true>
     */
    private function invalidSlugSet(): array
    {
        $set = [];
        foreach ($this->invalidPlugins() as $entry) {
            foreach ([$entry['folder'] ?? $entry['slug'], $entry['manifest_slug'] ?? null, $entry['slug']] as $name) {
                if (is_string($name) && $name !== '') {
                    $set[$this->folderKey($name)] = true;
                }
            }
        }

        return $set;
    }

    /**
     * Whether this not-booted set differs from the last one logged (and remember it for a day). The key is
     * not cleared when the set empties (that would cost a cache call on every healthy boot), so the expiry
     * bounds how long the exact same set can recur unlogged: at most one day. The admin notice is always live.
     *
     * @param  array<string, string>  $notBooted
     */
    private function notBootedSetChanged(array $notBooted): bool
    {
        ksort($notBooted);
        $signature = hash('sha256', (string) json_encode($notBooted));

        try {
            if (\Illuminate\Support\Facades\Cache::get('tncms.plugins.not_booted_signature') === $signature) {
                return false;
            }
            \Illuminate\Support\Facades\Cache::put('tncms.plugins.not_booted_signature', $signature, now()->addDay());
        } catch (\Throwable) {
            // fall through: log
        }

        return true;
    }

    /** Folder names compare case-insensitively on Windows, as PluginIdentity::discoveryError() does. */
    private function folderKey(string $name): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($name) : $name;
    }

    /**
     * A declared provider resolves to an existing file under the plugin's own src/ by its
     * PSR-4 path. Never class_exists(): that would include extension code (Phase 2).
     */
    public function providerFileResolves(Plugin $plugin, string $provider): bool
    {
        $provider = ltrim($provider, '\\');
        $prefix = 'Plugins\\'.Str::studly($plugin->slug).'\\';

        if ($provider === '' || ! str_starts_with($provider, $prefix) || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $provider) !== 1) {
            return false;
        }

        return is_file($plugin->srcPath().DIRECTORY_SEPARATOR.str_replace('\\', DIRECTORY_SEPARATOR, substr($provider, strlen($prefix))).'.php');
    }

    /**
     * Active plugins that do not boot because their requirements are not met.
     *
     * @return array<string, PluginDependencyReport>
     */
    public function dependencySkippedPlugins(): array
    {
        return $this->bootPlan()->skipped;
    }

    /**
     * Configured active but its runtime failed to load this request (see
     * $unloadable). Configured-active alone does not mean the plugin's code is
     * running; owner-sensitive callers such as content ownership check this.
     */
    public function isPluginUnloadable(string $slug): bool
    {
        // Deactivated since the failed boot: it is simply inactive now.
        return isset($this->unloadable[$slug]) && $this->isPluginActive($slug);
    }

    /**
     * Activate a plugin through the ONE canonical lifecycle
     * ({@see PluginLifecycleManager::activate()}): validate → requirements
     * (`requires`) → before_activate →
     * migrate → seed → verify → mark active → after_activate. True when the plugin
     * is active afterwards (newly or already); false when it is missing/invalid,
     * a requirement is unmet, or any required lifecycle step failed — it is then
     * NOT active. Use PluginLifecycleManager::activate() for the reason.
     * Idempotent: an already-active plugin reruns nothing.
     * Booting happens on the next request (or call bootActivePlugins()).
     *
     * This used to only add the slug to
     * the registry, so a plugin could be reported active without its tables.
     */
    public function activatePlugin(string $slug, ?LifecycleActor $actor = null): bool
    {
        /** @var PluginLifecycleManager $lifecycle */
        $lifecycle = app('cms.plugin_lifecycle');

        // The lifecycle authorizes the actor (Super Administrator or trusted command),
        // takes the plugin's operation lock and journals the activation.
        return $lifecycle->activate($slug, $actor)->success;
    }

    /**
     * Registry primitive: add the slug to the active set (and drop a cached route
     * table). Runs NO migration, seeder, verification or hook.
     *
     * @internal Called only by {@see PluginLifecycleManager::activate()} after the
     *           plugin's lifecycle succeeded. Not a supported activation API; use
     *           {@see activatePlugin()} or `cms.plugin_lifecycle`.
     *
     * Refused (`lifecycle_operation_required`) unless the caller runs inside a
     * `plugin.activate` lifecycle operation of this process: the plugin's operation lock held and a
     * committed `started` journal row without its outcome yet.
     */
    public function markPluginActive(string $slug, ?LifecycleActor $actor = null, ?string $operationId = null): bool
    {
        // Super Administrator or trusted command only.
        LifecycleActor::authorize($actor, 'plugin.activate', $slug);
        $this->assertInLifecycleOperation('plugin.activate', $slug);

        $plugin = $this->findPlugin($slug);

        if ($plugin === null) {
            return false;
        }

        // The record names exactly the version and manifest bytes this activation validated.
        $record = \TheNguyen\CMS\FaultIsolation\ActivationRecord::make($plugin->version, $plugin->path.DIRECTORY_SEPARATOR.'plugin.json', $operationId ?? (string) Str::uuid());

        $this->mutateActiveState(static fn (array $active, array $records): array => [
            in_array($slug, $active, true) ? $active : [...$active, $slug],
            [...$records, $slug => $record],
        ]);

        $this->invalidateRouteCache();

        return true;
    }

    /**
     * Deactivate a plugin through the ONE canonical lifecycle ({@see PluginLifecycleManager::deactivate()}):
     * authorized, under the plugin's operation lock, journaled, before/after_deactivate hooks. False when
     * refused (busy, audit unavailable, an active plugin requires it) or when it was not active.
     * Migrations are never rolled back.
     *
     * This used to write the registry directly (authorized, but
     * without the plugin lock, the journal or the hooks).
     */
    public function deactivatePlugin(string $slug, ?LifecycleActor $actor = null): bool
    {
        /** @var PluginLifecycleManager $lifecycle */
        $lifecycle = app('cms.plugin_lifecycle');

        return $lifecycle->deactivate($slug, $actor);
    }

    /**
     * Registry primitive: remove the slug from the active set. Idempotent (false when it was not active).
     * Refused (false) while an active plugin requires it.
     *
     * @internal Called only by {@see PluginLifecycleManager::deactivate()}; refused
     *           (`lifecycle_operation_required`) outside a `plugin.deactivate` lifecycle operation of this
     *           process. Use {@see deactivatePlugin()} or `cms.plugin_lifecycle`.
     */
    public function markPluginInactive(string $slug, ?LifecycleActor $actor = null): bool
    {
        // Super Administrator or trusted command only.
        LifecycleActor::authorize($actor, 'plugin.deactivate', $slug);
        $this->assertInLifecycleOperation('plugin.deactivate', $slug);

        if ($this->dependencies()->deactivationBlockersOf($slug) !== []) {
            return false;
        }

        $wasActive = false;
        $this->mutateActiveState(static function (array $active, array $records) use ($slug, &$wasActive): ?array {
            $wasActive = in_array($slug, $active, true);

            if (! $wasActive && ! isset($records[$slug])) {
                return null;
            }

            unset($records[$slug]);

            return [array_values(array_filter($active, static fn (string $s): bool => $s !== $slug)), $records];
        }, $actor);
        $changed = $wasActive;

        if (! $changed) {
            return false;
        }

        $this->revokeTrustedScriptApprovals($slug);
        $this->forgetPluginViews($slug);
        $this->invalidateRouteCache();

        return true;
    }

    /**
     * Verified legacy backfill (Fault Isolation §5.3, C8 fail-closed). Run ONLY by the Core
     * migration that introduces activation records (an operator-authorized install or upgrade,
     * `SystemContext::migration`). A committed-active plugin gets a record only if it is
     * discovered, valid, its database verifies, its `requires` (plugins, tncms, php) are met
     * and its providers resolve. Otherwise no record: it stays "Activation required" and is
     * listed. Never activates, deactivates or runs plugin code; an existing record is kept.
     *
     * @return array<string, string> slug => 'recorded' | 'kept' | refusal reason
     */
    public function backfillActivationRecords(\TheNguyen\CMS\Security\SystemContext $context): array
    {
        // One implementation, also runnable inside the previous release's updater (P09-NEW-001).
        $outcome = (new \TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill)->plugins($context);
        $this->flushRegistry();

        return $outcome;
    }

    /**
     * The registry primitives change the active set only inside the matching lifecycle
     * operation of this process (the plugin's operation lock held AND its `started` journal row open).
     */
    private function assertInLifecycleOperation(string $operation, string $slug): void
    {
        if (! ExtensionInstallTransaction::holds($this->pluginsRoot(), $slug)
            || ! app(\TheNguyen\CMS\Security\LifecycleJournal::class)->isOpen($operation, $slug)) {
            throw new \TheNguyen\CMS\Security\SecurityInvariantViolation('lifecycle_operation_required', 'The plugin registry changes only through the plugin lifecycle (cms.plugin_lifecycle).');
        }
    }

    /**
     * A cached route table (`route:cache`) bakes in the active plugins' routes and
     * the localized segments they were generated from; drop it so the next boot
     * rebuilds from the new active set.
     */
    private function invalidateRouteCache(): void
    {
        try {
            if (app()->routesAreCached()) {
                File::delete(app()->getCachedRoutesPath());
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** An inactive plugin's views and theme overrides stop resolving immediately. */
    private function forgetPluginViews(string $slug): void
    {
        try {
            if (app()->bound('cms.plugin_views')) {
                app('cms.plugin_views')->forget($slug);
            }
        } catch (\Throwable) {
            // Best-effort: the namespace is not registered on the next boot anyway.
        }
    }

    /**
     * Deactivation revokes every trusted external script approval the plugin
     * holds, so reactivating it can never
     * silently restore a third-party script: an administrator must approve
     * again. Best-effort — a failure here must not block deactivation, and the
     * scripts stop rendering anyway because only ACTIVE plugins are consulted.
     */
    private function revokeTrustedScriptApprovals(string $slug): void
    {
        try {
            if (app()->bound('cms.trusted_script_approvals')) {
                app('cms.trusted_script_approvals')->revokeAllForOwner($slug);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ---------------------------------------------------------------------
    // Booting active plugins
    // ---------------------------------------------------------------------

    /**
     * Boot every active, valid plugin: register PSR-4 autoload, its service
     * providers, view namespace, migrations, and web routes. Each plugin is
     * isolated in a try/catch so a single broken plugin is logged and skipped
     * without crashing the CMS. Call this from the service provider BEFORE the
     * frontend catch-all route is registered, so plugin routes take precedence.
     */
    public function bootActivePlugins(): void
    {
        // Dependencies boot before their
        // dependents; a plugin whose requirements are no longer met (or that is
        // in a cycle, or requires a skipped plugin) is not booted. Its configured
        // active state is left untouched, it is reported unloadable, and the
        // reason is logged, the same way a plugin that fails to register is isolated.
        $plan = $this->bootPlan();
        $plugins = $plan->plugins;

        // Configured active but not eligible (missing folder, invalid identity, no matching activation
        // record, unresolvable provider): it does not boot and runs no code. Say so instead of dropping it
        // silently; the state is listed by plugin:list and the admin.
        $notBooted = [];
        foreach ($this->configuredActiveStates() as $slug => $state) {
            if ($state !== self::STATE_ACTIVE && $state !== self::STATE_DEPENDENCY_SKIPPED) {
                $this->unloadable[$slug] = true;
                $notBooted[$slug] = $state;
            }
        }

        // TD-CORE-023 L-1: say it once per change of this set, not on every request; the admin notice and
        // plugin:list keep showing it. If the cache cannot answer, log as before.
        if ($notBooted !== [] && $this->notBootedSetChanged($notBooted)) {
            foreach ($notBooted as $slug => $state) {
                Log::warning('TN CMS: active plugin '.json_encode(mb_substr($slug, 0, 80)).' was not booted: '.$state.' (see plugin:list).');
            }
        }

        foreach ($plan->skipped as $slug => $report) {
            $this->unloadable[$slug] = true;
            Log::warning('TN CMS: plugin "'.$slug.'" was not booted: '.$report->message());
        }

        foreach ($plan->warnings as $slug => $report) {
            Log::warning('TN CMS: plugin "'.$slug.'" booted with unmet requirements (it cannot be re-activated until they are met): '.implode('; ', $report->messages()).'.');
        }

        // Two passes (P6.3). Pass 1 registers every active plugin's providers, views, and
        // migrations; pass 2 loads their web routes. Splitting the passes guarantees that ALL
        // plugin providers have registered their contributions — including build-time Route
        // Dictionary sources — BEFORE any plugin's routes are generated. Plugin routes are the
        // earliest boot-time consumer of the localized Route Dictionary (e.g. ecommerce's
        // reverse-route generation), so the source set must be complete first. For a single
        // active plugin the two passes are identical to the old per-plugin order.
        // Pass 1 is the dictionary registration window; a
        // plugin that reads the dictionary here fails alone (lifecycle exception).
        //
        // Fault Isolation §3.2: no catch-and-continue. Any Throwable escaping extension code (or the
        // Core registry it runs against) taints the process: it serves no request (Core 503 / non-zero
        // exit), and recovery is a new process. A partially registered plugin never keeps running.
        try {
            if (app()->bound('cms.localized_routes')) {
                app('cms.localized_routes')->openRegistration();
            }
        } catch (\Throwable $e) {
            throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('core:route-dictionary', 'register', $e);
        }

        foreach ($plugins as $plugin) {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'register');

            try {
                $this->registerPlugin($plugin);
            } catch (\Throwable $e) {
                $this->unloadable[$plugin->slug] = true;

                throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'register', $e);
            } finally {
                \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
            }
        }

        // Every source is registered: compose the Route Dictionary once and run
        // routes deferred by earlier providers (extension code), ahead of plugin routes.
        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugins:deferred-routes', 'routes');

        try {
            if (app()->bound('cms.localized_routes')) {
                app('cms.localized_routes')->finalize();
            }
        } catch (\Throwable $e) {
            throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugins:deferred-routes', 'routes', $e);
        } finally {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
        }

        foreach ($plugins as $plugin) {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'routes');

            try {
                $this->loadPluginRoutes($plugin);
            } catch (\Throwable $e) {
                $this->unloadable[$plugin->slug] = true;

                throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'routes', $e);
            } finally {
                \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
            }
        }
    }

    /** The plugin whose activation probe runs in this process right now (identity only). */
    public function probingPlugin(): ?Plugin
    {
        return $this->probing;
    }

    private ?Plugin $probing = null;

    /**
     * Core registries that this request has already frozen or composed (route matched, dictionary
     * composed). The probe gets fresh instances of these; the route dictionary set is pre-loaded with
     * the live (active) sources so collisions with the running extensions are detected. Everything
     * else is probed against the LIVE services and rolled back by {@see ProbeSandbox}.
     */
    private const PROBE_FRESH_INSTANCES = [
        'cms.permission',
        'cms.trusted_components',
        'cms.content.guards',
        'cms.sitemap_providers',
        \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class,
        \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer::class,
        'cms.localization.dictionary',
        'cms.localized_routes',
    ];

    /**
     * Activation probe D (Fault Isolation §4; review R1 M1). Runs the plugin's providers' register()
     * and boot(), its deferred localized routes and its route file in the activating process, against
     * the running extension set, then rolls the process state back. Returns a refusal reason when the
     * plugin would conflict with the running set (route dictionary source refused, e.g. a segment
     * collision with an active plugin); throws {@see \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed}
     * (taint) when plugin code throws. The frontend request context is not available to the probe.
     */
    public function probePlugin(Plugin $plugin): ?string
    {
        foreach ($plugin->providers as $provider) {
            if (! $this->providerFileResolves($plugin, $provider)) {
                throw new \RuntimeException('A declared service provider of the plugin does not resolve to a file under its src/ directory.');
            }
        }

        $this->ensurePluginAutoload($plugin);

        $app = app();
        $sourceRegistry = \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class;
        $live = $app->make($sourceRegistry);
        // Read without locking: all() locks the registry (composition read), which would refuse the
        // active plugins' own registrations later in this process.
        $liveSources = (fn (): array => $this->sources)->call($live);
        $liveRefused = array_keys($live->refusals());

        $sandbox = \TheNguyen\CMS\FaultIsolation\ProbeSandbox::capture($app, [self::class]);

        // While probing, the plugin's own files count as its identity for Core's call-site registries,
        // exactly as they will once it is active.
        $this->probing = $plugin;

        try {
            foreach (self::PROBE_FRESH_INSTANCES as $abstract) {
                $app->forgetInstance($abstract);
            }

            $fresh = $app->make($sourceRegistry);
            foreach ($liveSources as $source) {
                $fresh->register($source);
            }

            $registrar = $app->make('cms.localized_routes');
            $registrar->openRegistration();

            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'boot_probe');

            try {
                $instances = array_map(static fn (string $provider) => $app->resolveProvider($provider), $plugin->providers);

                foreach ($instances as $instance) {
                    $instance->register();
                }

                // Compose Core + active sources + the candidate (collision detection) and run deferred routes.
                $registrar->finalize();

                foreach ($instances as $instance) {
                    $instance->callBootingCallbacks();
                    if (method_exists($instance, 'boot')) {
                        $app->call([$instance, 'boot']);
                    }
                    $instance->callBootedCallbacks();
                }

                $this->loadPluginRoutes($plugin);
            } catch (\Throwable $e) {
                throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'boot_probe', $e);
            } finally {
                \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
            }

            // A conflict with the RUNNING set (an active plugin's source newly refused, e.g. a segment
            // collision) is refused here: activating would break plugins that work now. A refusal of the
            // candidate alone by Core policy keeps the existing contract (it activates and fails closed alone).
            $harmed = array_values(array_diff(array_keys($fresh->refusals()), $liveRefused, ['plugin:'.$plugin->slug]));

            return $harmed === [] ? null
                : 'The plugin conflicts with the running extensions: its route dictionary source would cause '.implode(', ', $harmed).' to be refused (for example a route segment collision). It was not activated.';
        } finally {
            $this->probing = null;
            $sandbox->restore();
        }
    }

    private function registerPlugin(Plugin $plugin): void
    {
        // 1. PSR-4 autoload for the plugin's src/ directory.
        $this->ensurePluginAutoload($plugin);

        // 2. Service providers declared in plugin.json. Eligibility already resolved each one to a
        //    file (never class_exists); a file that does not declare its class fails here and taints.
        foreach ($plugin->providers as $providerClass) {
            app()->register($providerClass);
        }

        // 3. View namespace: view('{slug}::name'), theme override first
        //    (themes/{theme}/views/plugins/{slug}/), then the plugin's views.
        app('cms.plugin_views')->register($plugin);

        // 4. Migration discovery: make every configured (or conventional)
        // migration directory visible to the migrator, so `php artisan migrate`
        // sees them too. Config-aware via plugin.json "database.migrations".
        foreach ($plugin->databaseMigrationPaths() as $migrations) {
            $this->loadMigrationsPath($migrations);
        }
    }

    private function loadPluginRoutes(Plugin $plugin): void
    {
        // A plugin whose route-segment source Core refused serves no routes: its
        // localized URLs would be wrong, so it fails closed alone.
        try {
            if (app(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class)->isRefused('plugin:'.$plugin->slug)) {
                Log::warning('TN CMS: routes skipped for plugin "'.$plugin->slug.'": its route dictionary source was refused.');

                return;
            }
        } catch (\Throwable) {
            // No registry (pre-install boot): load routes as before.
        }

        // 5. Web routes (wrapped in the web middleware group).
        $routes = $plugin->webRoutesFile();
        if ($routes !== null) {
            $reserved = $this->reservedCoreRoutes();

            // cms.plugin-active: a route table that outlives a deactivation (route cache,
            // a long-running worker) answers 404 for this plugin.
            Route::middleware(['web', 'cms.plugin-active:'.$plugin->slug])->group($routes);

            $this->refuseReservedPluginRoutes($plugin, $reserved);
        }
    }

    /**
     * Core's routes on its reserved SEO paths, keyed like RouteCollection keys them.
     *
     * @return array<string, \Illuminate\Routing\Route>
     */
    private function reservedCoreRoutes(): array
    {
        $out = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (\TheNguyen\CMS\Sitemap\ReservedSeoPaths::claims($route->uri())) {
                $out[self::routeKey($route)] = $route;
            }
        }

        return $out;
    }

    /**
     * A plugin may not serve /robots.txt, /sitemap.xml or /sitemaps/*:
     * a same-URI route would silently replace Core's endpoint. Its offending routes are
     * dropped and Core's are restored in place; its other routes load normally.
     *
     * @param  array<string, \Illuminate\Routing\Route>  $core
     */
    private function refuseReservedPluginRoutes(Plugin $plugin, array $core): void
    {
        $collection = Route::getRoutes();

        if (! $collection instanceof \Illuminate\Routing\RouteCollection) {
            return;
        }

        $marker = 'cms.plugin-active:'.$plugin->slug;
        $refused = [];

        foreach ($collection->getRoutes() as $route) {
            // The recovery prefix is reserved in the normal context too (NF-7g): a Path-scoped recovery
            // cookie is never delivered to extension code.
            if (in_array($marker, (array) $route->middleware(), true) && (\TheNguyen\CMS\Sitemap\ReservedSeoPaths::claims($route->uri())
                || $route->uri() === \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::ROUTE_PREFIX
                || str_starts_with($route->uri(), \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::ROUTE_PREFIX.'/'))) {
                $refused[spl_object_id($route)] = $route->uri();
            }
        }

        if ($refused === []) {
            return;
        }

        Log::warning('TN CMS: plugin "'.$plugin->slug.'" routes refused on reserved Core sitemap/robots paths: '.implode(', ', array_unique($refused)).'.');

        $fresh = new \Illuminate\Routing\RouteCollection;

        foreach ($collection->getRoutes() as $route) {
            if (! isset($refused[spl_object_id($route)])) {
                $fresh->add($route);
            } elseif (isset($core[self::routeKey($route)])) {
                $fresh->add($core[self::routeKey($route)]);
            }
        }

        app('router')->setRoutes($fresh);
    }

    /**
     * NF-7g: in the normal context the recovery prefix is reserved. Any route under it (an extension's
     * route file or a route a provider registers in boot()) is removed after the application booted,
     * so a Path-scoped recovery cookie is never delivered to extension code. Core registers none there.
     *
     * @return list<string> removed URIs
     */
    public function refuseReservedRecoveryRoutes(): array
    {
        $collection = Route::getRoutes();
        $prefix = \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::ROUTE_PREFIX;
        $removed = [];
        $fresh = new \Illuminate\Routing\RouteCollection;

        foreach ($collection->getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');

            if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                $removed[] = $uri;

                continue;
            }

            $fresh->add($route);
        }

        if ($removed !== []) {
            Log::warning('TN CMS: routes refused on the reserved recovery prefix: '.implode(', ', array_unique($removed)).'.');
            app('router')->setRoutes($fresh);
        }

        return $removed;
    }

    private static function routeKey(\Illuminate\Routing\Route $route): string
    {
        return implode('|', $route->methods()).$route->getDomain().$route->uri();
    }

    /**
     * Ensure the PSR-4 autoloader mapping `Plugins\{StudlySlug}\` → the plugin's
     * src/ directory is registered, so its classes load without a Composer dump.
     *
     * Idempotent per request (guarded by $this->autoloaded). This is the SAME
     * autoload logic the runtime boot uses (registerPlugin step 1), exposed publicly
     * so callers that inspect plugin classes outside the boot path — e.g. the
     * admin Plugin Manager checking provider availability right after activating a
     * plugin that was inactive at boot — register the loader before
     * class_exists(). Without this, class_exists() can falsely fail for a
     * just-activated plugin whose autoloader was never registered this request.
     */
    /**
     * The other plugin whose classes this process already loads under the same PHP namespace, or null.
     * Loaded classes cannot be unloaded, so code of $plugin must not run in this process while it is set.
     */
    public function phpNamespaceLoadedByOther(Plugin $plugin): ?string
    {
        $owner = $this->autoloadedNamespaces[PluginIdentity::phpNamespaceKey($plugin->slug)] ?? null;

        return $owner !== null && $owner !== $plugin->slug && PluginIdentity::usesPhpNamespace($plugin) ? $owner : null;
    }

    public function ensurePluginAutoload(Plugin $plugin): void
    {
        if (isset($this->autoloaded[$plugin->slug])) {
            return;
        }

        $this->autoloaded[$plugin->slug] = true;

        // One loader per PHP namespace: a twin (same Plugins\{Studly}\ key) never adds a second loader that could
        // answer for the other plugin's classes. The first to register (the booted one) keeps it.
        if (PluginIdentity::usesPhpNamespace($plugin)) {
            $key = PluginIdentity::phpNamespaceKey($plugin->slug);

            if (isset($this->autoloadedNamespaces[$key]) && $this->autoloadedNamespaces[$key] !== $plugin->slug) {
                return;
            }

            $this->autoloadedNamespaces[$key] = $plugin->slug;
        }

        $prefix = 'Plugins\\'.Str::studly($plugin->slug).'\\';
        $baseDir = $plugin->srcPath().DIRECTORY_SEPARATOR;

        spl_autoload_register(static function (string $class) use ($prefix, $baseDir): void {
            if (! str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $file = $baseDir.str_replace('\\', DIRECTORY_SEPARATOR, $relative).'.php';

            if (is_file($file)) {
                require $file;
            }
        });
    }

    /**
     * Whether a plugin provider class is actually loadable, using the SAME
     * autoload logic as runtime boot: the plugin's PSR-4 loader is ensured first,
     * then class_exists() is checked. This avoids false negatives for a plugin
     * that was inactive when the request booted (so bootActivePlugins did not
     * register its autoloader).
     */
    public function providerExists(Plugin $plugin, string $provider): bool
    {
        if ($provider === '') {
            return false;
        }

        $this->ensurePluginAutoload($plugin);

        return class_exists($provider);
    }

    /**
     * Warnings for any declared provider class that cannot be loaded (after
     * ensuring the plugin's autoloader). Empty when every provider resolves —
     * including for a plugin whose provider boots correctly at runtime.
     *
     * @return array<int, string>
     */
    public function pluginProviderWarnings(Plugin $plugin): array
    {
        $missing = [];

        foreach ($plugin->providers as $provider) {
            if ($provider !== '' && ! $this->providerExists($plugin, $provider)) {
                $missing[] = $provider;
            }
        }

        if ($missing === []) {
            return [];
        }

        return ['Provider class not found: '.implode(', ', $missing)];
    }

    /**
     * Make a plugin's migrations discoverable by the migrator (mirrors
     * ServiceProvider::loadMigrationsFrom without needing a provider instance).
     */
    private function loadMigrationsPath(string $path): void
    {
        app()->afterResolving('migrator', static function ($migrator) use ($path): void {
            $migrator->path($path);
        });
    }

    // ---------------------------------------------------------------------
    // Filament integration (generic — applies to every active plugin)
    // ---------------------------------------------------------------------

    /**
     * Fully-qualified Filament Resource classes declared by active plugins
     * (manifest "filament.resources"). Each plugin's PSR-4 autoloader is ensured
     * first, and only loadable classes are returned, so the admin panel can
     * register plugin resources without a Composer dump. Best-effort: a missing
     * DB or broken plugin yields fewer results, never an error.
     *
     * @return array<int, string>
     */
    public function activeFilamentResources(): array
    {
        return $this->collectActiveFilamentClasses(static fn (Plugin $p): array => $p->filamentResources);
    }

    /**
     * Fully-qualified Filament Page classes declared by active plugins
     * (manifest "filament.pages"). See activeFilamentResources().
     *
     * @return array<int, string>
     */
    public function activeFilamentPages(): array
    {
        return $this->collectActiveFilamentClasses(static fn (Plugin $p): array => $p->filamentPages);
    }

    /**
     * @param  callable(Plugin): array<int, string>  $extract
     * @return array<int, string>
     */
    private function collectActiveFilamentClasses(callable $extract): array
    {
        $classes = [];

        // A plugin skipped by the dependency boot plan (or ineligible) contributes no admin classes.
        // class_exists() includes plugin files: a Throwable there is extension code failing and
        // taints the process (Fault Isolation §3.2); a class without a file is simply absent.
        foreach ($this->bootPlan()->plugins as $plugin) {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'filament');

            try {
                $this->ensurePluginAutoload($plugin);

                foreach ($extract($plugin) as $class) {
                    if (class_exists($class)) {
                        $classes[$class] = true;
                    }
                }
            } catch (\Throwable $e) {
                throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'filament', $e);
            } finally {
                \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
            }
        }

        return array_keys($classes);
    }

    // ---------------------------------------------------------------------
    // Health
    // ---------------------------------------------------------------------

    /**
     * True when the framework is bound and plugin discovery runs without error.
     */
    public function extensionFrameworkReady(): bool
    {
        try {
            $this->plugins();

            return app()->bound('cms.extension');
        } catch (\Throwable) {
            return false;
        }
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    private function storeActive(array $slugs): void
    {
        $this->bootPlanCache = null;

        settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::ACTIVE_PLUGINS_KEY, array_values(array_unique($slugs)), 'array', [
            'is_public' => false,
            'autoload' => true,
            'description' => 'Active plugin slugs',
        ]);
        // SettingsManager::set() already clears the autoload cache.
    }

    /** @param  array<string, array>  $records */
    private function storeRecords(array $records): void
    {
        $this->bootPlanCache = null;

        settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::RECORDS_KEY, $records, 'array', [
            'is_public' => false,
            'autoload' => true,
            'description' => 'Plugin activation records (Fault Isolation)',
        ]);
    }

    private function buildFromPath(string $path): ?Plugin
    {
        $data = $this->readManifest($path);

        if ($data === null || $this->manifestErrors($data) !== []) {
            return null;
        }

        // An identity outside the grammar, or a folder that is not the slug, is reported by invalidPlugins().
        if (PluginIdentity::discoveryError(basename($path), (string) $data['slug']) !== null) {
            return null;
        }

        $providers = [];
        if (is_array($data['providers'] ?? null)) {
            foreach ($data['providers'] as $provider) {
                if (is_string($provider) && $provider !== '') {
                    $providers[] = $provider;
                }
            }
        }

        $filament = is_array($data['filament'] ?? null) ? $data['filament'] : [];

        return new Plugin(
            name: (string) $data['name'],
            slug: (string) $data['slug'],
            version: (string) $data['version'],
            author: (string) $data['author'],
            description: is_string($data['description'] ?? null) ? $data['description'] : '',
            path: $path,
            providers: $providers,
            requires: is_array($data['requires'] ?? null) ? $data['requires'] : [],
            requiresMalformed: array_key_exists('requires', $data) && $data['requires'] !== null && ! is_array($data['requires']),
            uninstaller: array_key_exists('uninstall', $data)
                ? (is_string($data['uninstall']) ? trim($data['uninstall']) : '')
                : null,
            homepage: $this->optionalString($data, 'homepage'),
            authorUri: $this->optionalString($data, 'author_uri'),
            supportEmail: $this->optionalString($data, 'support_email'),
            filamentResources: $this->stringList($filament['resources'] ?? null),
            filamentPages: $this->stringList($filament['pages'] ?? null),
            database: is_array($data['database'] ?? null) ? $data['database'] : [],
        );
    }

    /**
     * Normalise a manifest value into a list of non-empty FQCN strings.
     *
     * @return array<int, string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }

    /**
     * Read an optional non-empty string field from a manifest, or null.
     *
     * @param  array<string, mixed>  $data
     */
    private function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Why readManifest() returned null for an extension folder, naming the JSON parser error so the
     * invalid-extension list tells the author what to fix. Only called for folders already known to be invalid.
     */
    private function unreadableManifestReason(string $path): string
    {
        $jsonFile = $path.DIRECTORY_SEPARATOR.'plugin.json';

        if (! File::exists($jsonFile)) {
            return 'Missing plugin.json';
        }

        $data = json_decode((string) File::get($jsonFile), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return 'Invalid plugin.json: '.json_last_error_msg();
        }

        return is_array($data) ? 'Invalid plugin.json' : 'Invalid plugin.json: the top level must be a JSON object';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(string $path): ?array
    {
        $jsonFile = $path.DIRECTORY_SEPARATOR.'plugin.json';

        if (! File::exists($jsonFile)) {
            return null;
        }

        $data = json_decode((string) File::get($jsonFile), true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function manifestErrors(array $data): array
    {
        $missing = [];

        foreach (self::REQUIRED_MANIFEST_KEYS as $key) {
            $value = $data[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    private function dependencies(): PluginDependencyResolver
    {
        return app('cms.plugin_dependencies');
    }

    private function pluginsRoot(): string
    {
        return (string) config('cms.paths.plugins', base_path('plugins'));
    }
}
