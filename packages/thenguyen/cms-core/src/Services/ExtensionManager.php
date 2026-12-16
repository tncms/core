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
     * Plugin folders with a missing/invalid manifest (never crashes the system).
     *
     * @return array<int, array{slug: string, reason: string}>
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
                $invalid[] = ['slug' => $dir, 'reason' => $this->unreadableManifestReason($path)];

                continue;
            }

            $missing = $this->manifestErrors($data);

            if ($missing !== []) {
                $invalid[] = [
                    'slug' => is_string($data['slug'] ?? null) && $data['slug'] !== '' ? $data['slug'] : $dir,
                    'reason' => 'Missing required field(s): '.implode(', ', $missing),
                ];

                continue;
            }

            $identityError = PluginIdentity::discoveryError($dir, (string) $data['slug']);

            if ($identityError !== null) {
                $invalid[] = ['slug' => $dir, 'reason' => $identityError];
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
     * Read-modify-write of the active plugin list under the
     * extension-state lock, on the committed list (never a pre-lock or cached snapshot), so
     * concurrent activations and deactivations cannot lose each other's update.
     *
     * @param  \Closure(list<string>): ?list<string>  $mutate  null = no change
     */
    private function mutateActivePlugins(\Closure $mutate): bool
    {
        return \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, function () use ($mutate): bool {
            $next = $mutate(self::normalizeSlugs(settings()->readCommitted(self::ACTIVE_PLUGINS_KEY, [])));

            if ($next === null) {
                return false;
            }

            $this->storeActive($next);

            return true;
        });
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
        return $this->bootPlanCache ??= $this->dependencies()->bootPlan($this->activePlugins());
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
    public function markPluginActive(string $slug, ?LifecycleActor $actor = null): bool
    {
        // Super Administrator or trusted command only.
        LifecycleActor::authorize($actor, 'plugin.activate', $slug);
        $this->assertInLifecycleOperation('plugin.activate', $slug);

        if ($this->findPlugin($slug) === null) {
            return false;
        }

        $changed = $this->mutateActivePlugins(static fn (array $active): ?array => in_array($slug, $active, true) ? null : [...$active, $slug]);

        if ($changed) {
            $this->invalidateRouteCache();
        }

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

        $changed = $this->mutateActivePlugins(static fn (array $active): ?array => in_array($slug, $active, true)
            ? array_values(array_filter($active, static fn (string $s): bool => $s !== $slug))
            : null);

        if (! $changed) {
            return false;
        }

        $this->revokeTrustedScriptApprovals($slug);
        $this->forgetPluginViews($slug);
        $this->invalidateRouteCache();

        return true;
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

        // Configured active but not a valid discovered plugin (missing folder, or an identity invalidPlugins()
        // reports): it does not boot. Say so instead of dropping it silently.
        $discovered = array_map(static fn (Plugin $p): string => $p->slug, $this->plugins());
        foreach (array_diff($this->activePluginSlugs(), $discovered) as $slug) {
            Log::warning('TN CMS: active plugin '.json_encode(mb_substr($slug, 0, 80)).' was not booted: it is missing or its manifest or identity is invalid (see the invalid plugins list).');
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
        try {
            if (app()->bound('cms.localized_routes')) {
                app('cms.localized_routes')->openRegistration();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $failed = [];

        foreach ($plugins as $plugin) {
            try {
                $this->registerPlugin($plugin);
            } catch (\Throwable $e) {
                $failed[$plugin->slug] = true;
                $this->unloadable[$plugin->slug] = true;
                Log::error('TN CMS: failed to register plugin "'.$plugin->slug.'": '.$e->getMessage(), [
                    'exception' => $e,
                ]);
            }
        }

        // Every source is registered: compose the Route Dictionary once and run
        // routes deferred by earlier providers, ahead of plugin routes.
        //
        try {
            if (app()->bound('cms.localized_routes')) {
                app('cms.localized_routes')->finalize();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        foreach ($plugins as $plugin) {
            // A plugin whose registration failed serves no routes (no half-booted plugin).
            if (isset($failed[$plugin->slug])) {
                Log::warning('TN CMS: routes skipped for plugin "'.$plugin->slug.'": its registration failed.');

                continue;
            }

            try {
                $this->loadPluginRoutes($plugin);
            } catch (\Throwable $e) {
                Log::error('TN CMS: failed to load routes for plugin "'.$plugin->slug.'": '.$e->getMessage(), [
                    'exception' => $e,
                ]);
            }
        }
    }

    private function registerPlugin(Plugin $plugin): void
    {
        // 1. PSR-4 autoload for the plugin's src/ directory.
        $this->ensurePluginAutoload($plugin);

        // 2. Service providers declared in plugin.json.
        foreach ($plugin->providers as $providerClass) {
            if ($providerClass !== '' && class_exists($providerClass)) {
                app()->register($providerClass);
            } elseif ($providerClass !== '') {
                // A declared runtime that is not there: the plugin is not running.
                $this->unloadable[$plugin->slug] = true;
                Log::warning('TN CMS: provider class missing for plugin "'.$plugin->slug.'".');
            }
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
            if (in_array($marker, (array) $route->middleware(), true) && \TheNguyen\CMS\Sitemap\ReservedSeoPaths::claims($route->uri())) {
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

        try {
            // A plugin skipped by the dependency boot plan contributes no admin classes.
            foreach ($this->bootPlan()->plugins as $plugin) {
                $this->ensurePluginAutoload($plugin);

                foreach ($extract($plugin) as $class) {
                    if (class_exists($class)) {
                        $classes[$class] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // Best-effort: never break panel construction over a plugin issue.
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
            description: (string) ($data['description'] ?? ''),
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
