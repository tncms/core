<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Providers;

use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use TheNguyen\CMS\Console\Commands\ClearSettingsCacheCommand;
use TheNguyen\CMS\Console\Commands\DemoImportCommand;
use TheNguyen\CMS\Console\Commands\DemoListCommand;
use TheNguyen\CMS\Console\Commands\DemoResetCommand;
use TheNguyen\CMS\Console\Commands\DiagnoseLocalizationCommand;
use TheNguyen\CMS\Console\Commands\MenuLocalizedUrlRepairCommand;
use TheNguyen\CMS\Console\Commands\PluginActivateCommand;
use TheNguyen\CMS\Console\Commands\PluginDeactivateCommand;
use TheNguyen\CMS\Console\Commands\PluginListCommand;
use TheNguyen\CMS\Console\Commands\SlugRebuildCommand;
use TheNguyen\CMS\Console\Commands\ThemePublishCommand;
use TheNguyen\CMS\Contracts\AdjacentPostResolver;
use TheNguyen\CMS\Contracts\PostBreadcrumbResolver;
use TheNguyen\CMS\Contracts\PublicAuthorResolver;
use TheNguyen\CMS\Contracts\RelatedPostResolver;
use TheNguyen\CMS\Http\Middleware\RedirectDefaultLocalePrefix;
use TheNguyen\CMS\Localization\Contracts\LanguageConfigurationContract;
use TheNguyen\CMS\Localization\Contracts\LocalizationStrategyContract;
use TheNguyen\CMS\Localization\Contracts\PublicLocaleContextContract;
use TheNguyen\CMS\Localization\CurrentLocalizationContextFactory;
use TheNguyen\CMS\Localization\CurrentResourceContext;
use TheNguyen\CMS\Localization\CurrentResourcePublisher;
use TheNguyen\CMS\Localization\LanguageConfiguration;
use TheNguyen\CMS\Localization\LocaleSwitchTargetService;
use TheNguyen\CMS\Localization\LocalizationStrategyRegistry;
use TheNguyen\CMS\Localization\LocalizedResourceResolverRegistry;
use TheNguyen\CMS\Localization\LocalizedUrlGenerator;
use TheNguyen\CMS\Localization\PublicLocaleContext;
use TheNguyen\CMS\Localization\Resolvers\CategoryResolver;
use TheNguyen\CMS\Localization\Resolvers\HomeResolver;
use TheNguyen\CMS\Localization\Resolvers\PageResolver;
use TheNguyen\CMS\Localization\Resolvers\PostResolver;
use TheNguyen\CMS\Localization\Resolvers\TagResolver;
use TheNguyen\CMS\Localization\Strategies\PrefixLocalizationStrategy;
use TheNguyen\CMS\Localization\Strategies\SessionLocalizationStrategy;
use TheNguyen\CMS\Models\Content;
use TheNguyen\CMS\Models\ContentTranslation;
use TheNguyen\CMS\Models\Menu;
use TheNguyen\CMS\Models\MenuItem;
use TheNguyen\CMS\Models\MenuItemTranslation;
use TheNguyen\CMS\Models\MenuTranslation;
use TheNguyen\CMS\Models\Setting;
use TheNguyen\CMS\Models\SettingTranslation;
use TheNguyen\CMS\Models\Slug;
use TheNguyen\CMS\Models\Term;
use TheNguyen\CMS\Models\TermTranslation;
use TheNguyen\CMS\Models\Widget as WidgetModel;
use TheNguyen\CMS\Models\WidgetArea;
use TheNguyen\CMS\Models\WidgetTranslation;
use TheNguyen\CMS\Registries\ComponentRegistry;
use TheNguyen\CMS\Registries\SectionRegistry;
use TheNguyen\CMS\Services\AccountManager;
use TheNguyen\CMS\Services\AssetRegistry;
use TheNguyen\CMS\Services\Blog\DefaultAdjacentPostResolver;
use TheNguyen\CMS\Services\Blog\DefaultPostBreadcrumbResolver;
use TheNguyen\CMS\Services\Blog\DefaultPublicAuthorResolver;
use TheNguyen\CMS\Services\Blog\DefaultRelatedPostResolver;
use TheNguyen\CMS\Services\Blog\PostTaxonomyProjector;
use TheNguyen\CMS\Services\Blog\RelatedContentSelector;
use TheNguyen\CMS\Services\CmsCachePolicy;
use TheNguyen\CMS\Services\ContentManager;
use TheNguyen\CMS\Services\DemoImporter;
use TheNguyen\CMS\Services\DemoMenuImporter;
use TheNguyen\CMS\Services\DemoPageImporter;
use TheNguyen\CMS\Services\ExtensionInstaller;
use TheNguyen\CMS\Services\ExtensionInstallFilesystem;
use TheNguyen\CMS\Services\ExtensionInstallTransaction;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Services\ExtensionTranslationManager;
use TheNguyen\CMS\Services\FormHookBridge;
use TheNguyen\CMS\Services\FrontendAuthManager;
use TheNguyen\CMS\Services\HomepageResolver;
use TheNguyen\CMS\Services\HookManager;
use TheNguyen\CMS\Services\HtmlSanitizer;
use TheNguyen\CMS\Services\InstallerManager;
use TheNguyen\CMS\Services\LanguageManager;
use TheNguyen\CMS\Services\LayoutEditor;
use TheNguyen\CMS\Services\LocalePreferenceManager;
use TheNguyen\CMS\Services\LocalizedContentUrlService;
use TheNguyen\CMS\Services\MaintenanceManager;
use TheNguyen\CMS\Services\MediaManager;
use TheNguyen\CMS\Services\MenuManager;
use TheNguyen\CMS\Services\MenuMegaDataProvider;
use TheNguyen\CMS\Services\PageTemplateRegistry;
use TheNguyen\CMS\Services\PermalinkManager;
use TheNguyen\CMS\Services\PermissionManager;
use TheNguyen\CMS\Services\PluginAssetPublisher;
use TheNguyen\CMS\Services\PluginDatabaseManager;
use TheNguyen\CMS\Services\PluginDependencyResolver;
use TheNguyen\CMS\Services\PluginInstallationGuard;
use TheNguyen\CMS\Services\PluginLifecycleManager;
use TheNguyen\CMS\Services\PresetRepository;
use TheNguyen\CMS\Services\PreviewManager;
use TheNguyen\CMS\Services\PreviewUrlService;
use TheNguyen\CMS\Services\PublicContentCacheManager;
use TheNguyen\CMS\Services\ScriptManager;
use TheNguyen\CMS\Services\ScriptSettingsRegistrar;
use TheNguyen\CMS\Services\SectionDataProvider;
use TheNguyen\CMS\Services\SectionFieldLocalizer;
use TheNguyen\CMS\Services\SectionResolver;
use TheNguyen\CMS\Services\SeoManager;
use TheNguyen\CMS\Services\SettingsManager;
use TheNguyen\CMS\Services\ShortcodeManager;
use TheNguyen\CMS\Services\SlugManager;
use TheNguyen\CMS\Services\TaxonomyManager;
use TheNguyen\CMS\Services\ThemeAssetManifestResolver;
use TheNguyen\CMS\Services\ThemeAssetPublisher;
use TheNguyen\CMS\Services\ThemeCustomCssManager;
use TheNguyen\CMS\Services\ThemeManager;
use TheNguyen\CMS\Services\ThemeOptionManager;
use TheNguyen\CMS\Services\ThemePageReferenceResolver;
use TheNguyen\CMS\Services\UserDeletionManager;
use TheNguyen\CMS\Services\WidgetManager;
use TheNguyen\CMS\Support\CmsPath;
use TheNguyen\CMS\Support\Hooks\HookContext;
use TheNguyen\CMS\Support\Hooks\HookDefinition;
use TheNguyen\CMS\Widgets\CategoriesWidget;
use TheNguyen\CMS\Widgets\HtmlWidget;
use TheNguyen\CMS\Widgets\RecentPostsWidget;
use TheNguyen\CMS\Widgets\TextWidget;

class CmsServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__.'/../../config/cms.php';

    private const CONFIG_SECTIONS_PATH = __DIR__.'/../../config/cms-sections.php';

    private const CONFIG_COMPONENTS_PATH = __DIR__.'/../../config/cms-components.php';

    private const ROUTES_WEB = __DIR__.'/../../routes/web.php';

    private const ROUTES_INSTALLER = __DIR__.'/../../routes/installer.php';

    private const ROUTES_UPGRADE = __DIR__.'/../../routes/upgrade.php';

    private const ROUTES_AUTH = __DIR__.'/../../routes/auth.php';

    private const ROUTES_ACCOUNT = __DIR__.'/../../routes/account.php';

    private const ROUTES_FRONTEND = __DIR__.'/../../routes/frontend.php';

    private const ROUTES_PREVIEW = __DIR__.'/../../routes/preview.php';

    private const MIGRATIONS_PATH = __DIR__.'/../../database/migrations';

    /** Setting holding the Core version whose first boot already ensured the uploads guard. */
    public const UPLOADS_GUARD_VERSION_KEY = 'media.uploads_guard_core_version';

    public function register(): void
    {
        // P09-NEW-002: a failed MySQL/MariaDB connect is remembered briefly for this request (application
        // instance), so a database outage costs a request one bounded connect (config/database.php
        // ATTR_TIMEOUT), not one per subsystem.
        $this->app->singleton(\TheNguyen\CMS\Support\Database\ConnectFailureMemo::class);
        $this->app->bind('db.connector.mysql', \TheNguyen\CMS\Support\Database\FailFastMySqlConnector::class);
        $this->app->bind('db.connector.mariadb', \TheNguyen\CMS\Support\Database\FailFastMariaDbConnector::class);

        // Fault Isolation §7: decide ONCE, before any extension code, whether this process is a
        // recovery context. A recovery process uses no route or event cache built with extensions
        // active (R8, AR-13) and renders non-debug whatever APP_DEBUG says (AR-2 L7).
        if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::decide($this->app->basePath()) !== null) {
            $this->app->instance('routes.cached', false);
            $this->app->instance('events.cached', false);
            $this->app['config']->set('app.debug', false);
        }

        $this->mergeConfigFrom(self::CONFIG_PATH, 'cms');
        $this->mergeConfigFrom(self::CONFIG_SECTIONS_PATH, 'cms-sections');
        $this->mergeConfigFrom(self::CONFIG_COMPONENTS_PATH, 'cms-components');
        $this->registerUploadsDisk();

        // Translation Engine foundation (Phase 8.0): the reusable localization
        // platform service. Additive — nothing consumes it yet.
        $this->app->register(\TheNguyen\CMS\Translation\TranslationServiceProvider::class);

        // Revision Foundation (Phase 9.0A): the reusable, locale-aware content
        // revision platform. Additive and OFF by default (revisions.enabled) —
        // nothing consumes it yet and no existing behaviour changes.
        $this->app->register(\TheNguyen\CMS\Revision\RevisionServiceProvider::class);

        $this->app->singleton('cms.settings', fn () => new SettingsManager);
        $this->app->alias('cms.settings', SettingsManager::class);

        // Canonical CMS Cache policy. Single authority for
        // "is TNCMS application optimization caching enabled?" — read by
        // audited Core optimization caches (e.g. cms.public_cache) and the
        // future plugin seam. Governs application caches only; never sessions,
        // auth, locks, rate limiting or framework build caches.
        $this->app->singleton('cms.cache_policy', fn () => new CmsCachePolicy);
        $this->app->alias('cms.cache_policy', CmsCachePolicy::class);

        // Core Mail Platform. One resolver, one
        // settings authority (cms_settings via SettingsManager), one secret authority
        // (Laravel Crypt). Laravel Mail remains the transport; these auto-wire SettingsManager.
        $this->app->singleton(\TheNguyen\CMS\Mail\MailSettingsRepository::class);
        $this->app->singleton(\TheNguyen\CMS\Mail\MailSettingsValidator::class);
        $this->app->singleton(\TheNguyen\CMS\Mail\MailConfigurationResolver::class);
        $this->app->singleton(\TheNguyen\CMS\Mail\MailConfigurationBridge::class);
        $this->app->singleton(\TheNguyen\CMS\Mail\MailConnectionTester::class);

        $this->app->singleton('cms.slug', fn () => new SlugManager);
        $this->app->alias('cms.slug', SlugManager::class);

        // Public content resolution cache (v1.0.0-beta.6.3).
        $this->app->singleton('cms.public_cache', fn () => new PublicContentCacheManager);
        $this->app->alias('cms.public_cache', PublicContentCacheManager::class);

        // CMS Cache operations & diagnostics. The warmer is the
        // bounded, single-flight warm mechanism for the one managed domain
        // (public_content); diagnostics is the read-only aggregator over the
        // existing policy + public-cache authorities. Neither is a second policy
        // or cache authority.
        $this->app->singleton('cms.cache_warmer', fn ($app) => new \TheNguyen\CMS\Services\Cache\PublicContentCacheWarmer(
            $app->make('cms.public_cache'),
            $app->make('cms.slug'),
        ));
        $this->app->alias('cms.cache_warmer', \TheNguyen\CMS\Services\Cache\PublicContentCacheWarmer::class);

        $this->app->singleton('cms.cache_diagnostics', fn ($app) => new \TheNguyen\CMS\Services\Cache\CmsCacheDiagnostics(
            $app->make('cms.cache_policy'),
            $app->make('cms.public_cache'),
            $app->make('cms.cache_warmer'),
        ));
        $this->app->alias('cms.cache_diagnostics', \TheNguyen\CMS\Services\Cache\CmsCacheDiagnostics::class);

        // Frontend/runtime optimization. The policy is the
        // response/runtime settings authority (optimize.response.*) — NOT a second
        // cache authority; cms.cache_policy still owns CMS caching. Runtime
        // diagnostics is the read-only aggregator over the response policy + the
        // existing cache diagnostics, plus a bounded static-asset capability probe.
        $this->app->singleton('cms.optimization_policy', fn () => new \TheNguyen\CMS\Services\CmsOptimizationPolicy);
        $this->app->alias('cms.optimization_policy', \TheNguyen\CMS\Services\CmsOptimizationPolicy::class);

        $this->app->singleton('cms.runtime_diagnostics', fn ($app) => new \TheNguyen\CMS\Services\Cache\CmsRuntimeDiagnostics(
            $app->make('cms.optimization_policy'),
            $app->make('cms.cache_diagnostics'),
        ));
        $this->app->alias('cms.runtime_diagnostics', \TheNguyen\CMS\Services\Cache\CmsRuntimeDiagnostics::class);

        // Preview infrastructure (v1.0.0-beta.7.1.16): secure temporary signed
        // previews of unpublished content for core + plugin content types.
        $this->app->singleton('cms.preview', fn () => new PreviewManager);
        $this->app->alias('cms.preview', PreviewManager::class);

        // Admin Form Hook Bridge (v1.0.0-beta.7.1.12.2): lets plugins reshape
        // TN CMS-owned admin form schemas and append regions via filters.
        $this->app->singleton('cms.form_hooks', fn () => new FormHookBridge);
        $this->app->alias('cms.form_hooks', FormHookBridge::class);

        $this->app->singleton('cms.html', fn () => new HtmlSanitizer);
        $this->app->alias('cms.html', HtmlSanitizer::class);

        // Global Script Manager (v1.0.0-beta.7.1.13): safe frontend head/footer
        // scripts, verification meta, JSON-LD, and trusted iframe embeds.
        $this->app->singleton('cms.scripts', fn () => new ScriptManager);
        $this->app->alias('cms.scripts', ScriptManager::class);

        // Global Script Settings render bridge (v1.0.0-beta.7.1.13.2): registers
        // admin-managed scripts.* settings into the ScriptManager at render time.
        $this->app->singleton('cms.script_settings', fn ($app) => new ScriptSettingsRegistrar($app->make('cms.settings')));
        $this->app->alias('cms.script_settings', ScriptSettingsRegistrar::class);

        // Asset Registry (v1.0.0-beta.7.1.13.1): themes/plugins register &
        // enqueue frontend/admin CSS/JS by handle, with dependency resolution.
        $this->app->singleton('cms.assets', fn () => new AssetRegistry);
        $this->app->alias('cms.assets', AssetRegistry::class);

        // Extension trust: server-derived plugin
        // identity, administrator approvals, and the trusted external script
        // registry. All three are stateless singletons — per-request state lives
        // on the Request's attributes — so they are safe under persistent workers.
        $this->app->singleton('cms.extension_identity', fn ($app) => new \TheNguyen\CMS\Services\ExtensionIdentityResolver($app->make('cms.extension')));
        $this->app->alias('cms.extension_identity', \TheNguyen\CMS\Services\ExtensionIdentityResolver::class);
        $this->app->singleton('cms.trusted_script_approvals', fn () => new \TheNguyen\CMS\Services\TrustedScriptApprovalStore);
        $this->app->alias('cms.trusted_script_approvals', \TheNguyen\CMS\Services\TrustedScriptApprovalStore::class);
        $this->app->singleton('cms.trusted_scripts', fn ($app) => new \TheNguyen\CMS\Services\TrustedExternalScriptRegistry(
            $app->make('cms.extension'),
            $app->make('cms.extension_identity'),
            $app->make('cms.trusted_script_approvals'),
        ));
        $this->app->alias('cms.trusted_scripts', \TheNguyen\CMS\Services\TrustedExternalScriptRegistry::class);

        // Trusted interactive components. Provider
        // registrations live for the app lifetime and freeze at the first matched
        // route; vault, diagnostics and nesting state live on the Request.
        $this->app->singleton('cms.trusted_components', fn ($app) => new \TheNguyen\CMS\Services\TrustedComponentRegistry(
            $app->make('cms.extension_identity'),
            new \TheNguyen\CMS\Support\TrustedComponents\ReadOnlyRenderGuard,
        ));
        $this->app->alias('cms.trusted_components', \TheNguyen\CMS\Services\TrustedComponentRegistry::class);

        // Content response, SEO context and ownership.
        // None of these hold per-request state; SEO providers live for the app
        // lifetime like trusted components.
        $this->app->singleton('cms.content_ownership', fn ($app) => new \TheNguyen\CMS\Content\Extension\ContentOwnershipRegistry(
            $app->make('cms.extension'),
            $app->make('cms.extension_identity'),
        ));
        $this->app->alias('cms.content_ownership', \TheNguyen\CMS\Content\Extension\ContentOwnershipRegistry::class);
        $this->app->singleton('cms.content_ownership_admin', fn ($app) => new \TheNguyen\CMS\Content\Extension\ContentOwnershipAdmin(
            $app->make('cms.extension'),
            $app->make('cms.extension_identity'),
        ));
        $this->app->alias('cms.content_ownership_admin', \TheNguyen\CMS\Content\Extension\ContentOwnershipAdmin::class);
        $this->app->singleton('cms.content_seo', fn ($app) => new \TheNguyen\CMS\Content\Extension\ContentSeoRegistry(
            $app->make('cms.extension_identity'),
        ));
        $this->app->alias('cms.content_seo', \TheNguyen\CMS\Content\Extension\ContentSeoRegistry::class);
        $this->app->singleton('cms.content_response', fn ($app) => new \TheNguyen\CMS\Content\Extension\ContentResponsePipeline(
            $app->make('cms.content_ownership'),
            $app->make('cms.content_seo'),
        ));
        $this->app->alias('cms.content_response', \TheNguyen\CMS\Content\Extension\ContentResponsePipeline::class);

        // Sitemap index + plugin providers.
        $this->app->singleton('cms.sitemap_providers', fn ($app) => new \TheNguyen\CMS\Sitemap\SitemapProviderRegistry(
            $app->make('cms.extension_identity'),
            $app->make('cms.extension'),
        ));
        $this->app->alias('cms.sitemap_providers', \TheNguyen\CMS\Sitemap\SitemapProviderRegistry::class);
        $this->app->singleton('cms.sitemap', fn ($app) => new \TheNguyen\CMS\Sitemap\SitemapManager(
            $app->make('cms.sitemap_providers'),
            $app->make('cms.extension_identity'),
        ));
        $this->app->alias('cms.sitemap', \TheNguyen\CMS\Sitemap\SitemapManager::class);
        // Operator policy + read-only diagnostics.
        $this->app->singleton('cms.sitemap_settings', fn () => new \TheNguyen\CMS\Sitemap\SitemapSettings);
        $this->app->alias('cms.sitemap_settings', \TheNguyen\CMS\Sitemap\SitemapSettings::class);
        $this->app->singleton('cms.sitemap_diagnostics', fn () => new \TheNguyen\CMS\Sitemap\SitemapDiagnostics);
        $this->app->alias('cms.sitemap_diagnostics', \TheNguyen\CMS\Sitemap\SitemapDiagnostics::class);

        // Frontend Authentication (v1.0.0-beta.7.1.14): registration, login,
        // logout, password reset, and the session/device invalidation policy on
        // the shared web guard. One users table; roles decide capability.
        $this->app->singleton('cms.frontend_auth', fn () => new FrontendAuthManager);
        $this->app->alias('cms.frontend_auth', FrontendAuthManager::class);

        // Account Foundation (v1.0.0-beta.7.1.15). Profile/email/password/
        // preference updates + extensible account navigation for logged-in
        // frontend users. Owns identity/security/preferences only; customer,
        // order, and membership data belong to plugins via the account hooks.
        $this->app->singleton('cms.account', fn ($app) => new AccountManager($app->make('cms.frontend_auth')));
        $this->app->alias('cms.account', AccountManager::class);

        // Account Extension Registry: plugins add their own account
        // navigation entries in their own namespace; Core and other plugins' entries
        // cannot be replaced or removed.
        $this->app->singleton('cms.account.extensions', fn ($app) => new \TheNguyen\CMS\Account\AccountExtensionRegistry(
            $app->make('cms.extension_identity'),
            $app->make('cms.extension'),
        ));
        $this->app->alias('cms.account.extensions', \TheNguyen\CMS\Account\AccountExtensionRegistry::class);

        // Frontend system-page view resolver.
        // The ONE Core-owned theme-first resolver for the non-content frontend
        // system pages (login, register, forgot/reset password, account dashboard,
        // search). Each page is addressed by a fixed key => [theme override, Core
        // fallback]; no request input can ever select an arbitrary view. Themed
        // error pages keep their own richer recursion-guarded responder as a
        // specialized sibling of the same precedence policy.
        $this->app->singleton('cms.system_view', fn () => new \TheNguyen\CMS\View\SystemViewResolver);
        $this->app->alias('cms.system_view', \TheNguyen\CMS\View\SystemViewResolver::class);

        // The ONE URL contract for Core's auth/account
        // routes and their locale-prefixed `.localized` twins (cms_localized_route()).
        $this->app->singleton('cms.localized_route_url', fn ($app) => new \TheNguyen\CMS\Localization\LocalizedRouteUrl($app->make('cms.language')));
        $this->app->alias('cms.localized_route_url', \TheNguyen\CMS\Localization\LocalizedRouteUrl::class);

        // User deletion lifecycle authority (
        // v1.0.0-beta.7.1.31). The single Core-owned path for deleting user
        // accounts, with a synchronous typed vetoable pre-delete contract. A veto
        // aborts before the row + its FK cascade are removed; an unexpected
        // handler failure fails closed. NOT the fire-and-forget HookManager — a
        // veto is honoured and a thrown error is never swallowed.
        $this->app->singleton('cms.user.deletion', fn () => new UserDeletionManager);
        $this->app->alias('cms.user.deletion', UserDeletionManager::class);

        // Hooks & Shortcodes foundation (v1.0.0-beta.7.1.11). In-process actions /
        // filters and content shortcodes; ShortcodeManager applies the
        // cms.shortcode.output filter through HookManager. NOT a webhook system.
        $this->app->singleton('cms.hooks', fn () => new HookManager);
        $this->app->alias('cms.hooks', HookManager::class);

        $this->app->singleton('cms.shortcodes', fn ($app) => new ShortcodeManager($app->make('cms.hooks')));
        $this->app->alias('cms.shortcodes', ShortcodeManager::class);

        $this->app->singleton('cms.content', fn ($app) => new ContentManager(
            $app->make('cms.slug'),
            $app->make('cms.html'),
        ));
        $this->app->alias('cms.content', ContentManager::class);

        // Structured-content authority.
        $this->app->singleton('cms.content.guards', fn ($app) => new \TheNguyen\CMS\ContentAuthority\ContentWriteGuardRegistry($app->make('cms.extension_identity')));
        $this->app->alias('cms.content.guards', \TheNguyen\CMS\ContentAuthority\ContentWriteGuardRegistry::class);
        $this->app->singleton('cms.content.gate', fn ($app) => new \TheNguyen\CMS\ContentAuthority\ContentWriteGate($app->make('cms.permission'), $app->make('cms.content.guards')));
        $this->app->alias('cms.content.gate', \TheNguyen\CMS\ContentAuthority\ContentWriteGate::class);
        // Public read-only content action decisions.
        $this->app->singleton('cms.content.actions', fn ($app) => new \TheNguyen\CMS\ContentAuthority\ContentActionAuthority($app->make('cms.permission')));
        $this->app->alias('cms.content.actions', \TheNguyen\CMS\ContentAuthority\ContentActionAuthority::class);

        $this->app->singleton('cms.taxonomy', fn ($app) => new TaxonomyManager(
            $app->make('cms.slug'),
            $app->make('cms.html'),
        ));
        $this->app->alias('cms.taxonomy', TaxonomyManager::class);
        // Bounded, read-only term search + exact-id lookup for pickers and plugins.
        $this->app->singleton('cms.taxonomy.directory', fn ($app) => new \TheNguyen\CMS\Taxonomy\Directory\TaxonomyDirectory(
            $app->make('cms.localization.config'),
            $app->make('cms.localization.content_url'),
            $app->make('cms.settings'),
        ));
        $this->app->alias('cms.taxonomy.directory', \TheNguyen\CMS\Taxonomy\Directory\TaxonomyDirectory::class);
        // Public taxonomy narrowing of caller-owned Content queries + strict related content.
        $this->app->singleton('cms.taxonomy.content_constraint', fn () => new \TheNguyen\CMS\Taxonomy\Query\ContentTaxonomyConstraint);
        $this->app->alias('cms.taxonomy.content_constraint', \TheNguyen\CMS\Taxonomy\Query\ContentTaxonomyConstraint::class);

        $this->app->singleton('cms.media', fn () => new MediaManager);
        $this->app->alias('cms.media', MediaManager::class);

        // Owner-scoped frontend media library: the stable plugin-facing
        // API behind GET/POST /account/media. Authorization is enforced inside the service.
        $this->app->singleton('cms.media.frontend', fn ($app) => new \TheNguyen\CMS\Media\Frontend\FrontendMediaLibrary(
            $app->make('cms.media'),
            $app->make('cms.permission'),
            $app->make(\TheNguyen\CMS\Media\MediaUsage::class),
        ));
        $this->app->alias('cms.media.frontend', \TheNguyen\CMS\Media\Frontend\FrontendMediaLibrary::class);

        // Asset-by-ID lookup for plugins: bounded, read-only, DTO results, explicit scopes.
        $this->app->singleton('cms.media.assets', fn ($app) => new \TheNguyen\CMS\Media\MediaAssetDirectory($app->make('cms.permission')));
        $this->app->alias('cms.media.assets', \TheNguyen\CMS\Media\MediaAssetDirectory::class);

        // Dynamic mega-menu resolver (Phase 11D) — reuses the Editorial Query
        // Builder so post-driven mega sources resolve in core, never in Blade.
        $this->app->singleton('cms.menu_mega', fn ($app) => new MenuMegaDataProvider(
            $app->make('cms.section_data'),
        ));
        $this->app->alias('cms.menu_mega', MenuMegaDataProvider::class);

        $this->app->singleton('cms.menu', fn ($app) => new MenuManager(
            $app->make('cms.slug'),
            $app->make('cms.menu_mega'),
        ));
        $this->app->alias('cms.menu', MenuManager::class);

        // Widget Foundation (v1.0.0-beta.7).
        $this->app->singleton('cms.widget', fn () => new WidgetManager);
        $this->app->alias('cms.widget', WidgetManager::class);

        $this->app->singleton('cms.theme', fn () => new ThemeManager);

        // Theme-first plugin view namespaces.
        $this->app->singleton('cms.plugin_views', fn ($app) => new \TheNguyen\CMS\Services\PluginViewRegistry($app->make('cms.theme')));
        $this->app->alias('cms.plugin_views', \TheNguyen\CMS\Services\PluginViewRegistry::class);
        $this->app->alias('cms.theme', ThemeManager::class);

        // Theme asset publisher: copies themes/{slug}/assets into
        // public/themes/{slug} via `php artisan theme:publish` (v1.0.0-beta.7.1.12);
        // the atomic staged path (EG-6, v1.0.0-beta.7.1.24) backs activation.
        $this->app->singleton('cms.theme_publisher', fn ($app) => new ThemeAssetPublisher($app->make('cms.theme')));
        $this->app->alias('cms.theme_publisher', ThemeAssetPublisher::class);

        // Declarative theme asset manifest resolver (EG-6, v1.0.0-beta.7.1.24):
        // resolves theme.json "assets" (+ parent chain) into an owner-aware,
        // dependency-ordered plan applied to the Asset Registry.
        $this->app->singleton('cms.theme_assets', fn ($app) => new ThemeAssetManifestResolver($app->make('cms.theme')));
        $this->app->alias('cms.theme_assets', ThemeAssetManifestResolver::class);

        // Active-theme page-template registry: resolves
        // theme.json "page_templates" (+ parent chain) into the allowlist that
        // backs the Page editor selector and frontend template resolution.
        $this->app->singleton('cms.page_templates', fn ($app) => new PageTemplateRegistry($app->make('cms.theme')));
        $this->app->alias('cms.page_templates', PageTemplateRegistry::class);

        // Theme Options framework: schema from the active theme, values in
        // cms_settings (v0.9.9).
        $this->app->singleton('cms.theme_option', fn ($app) => new ThemeOptionManager($app->make('cms.theme')));
        $this->app->alias('cms.theme_option', ThemeOptionManager::class);

        // Theme Options `page` reference resolver:
        // turns a stored canonical page id into a public, locale-aware URL at read
        // time (published + non-deleted pages only), via the canonical URL service.
        $this->app->singleton('cms.theme_page_reference', fn ($app) => new ThemePageReferenceResolver(
            $app->make('cms.localization.content_url'),
        ));
        $this->app->alias('cms.theme_page_reference', ThemePageReferenceResolver::class);

        // Theme Custom CSS (v1.0.0-beta.7.1.13.4): admin-managed frontend/admin
        // CSS stored in the theme_options namespace, rendered through the Asset
        // Registry. Never echoes CSS directly.
        $this->app->singleton('cms.theme_custom_css', fn ($app) => new ThemeCustomCssManager($app->make('cms.theme_option')));
        $this->app->alias('cms.theme_custom_css', ThemeCustomCssManager::class);

        $this->app->singleton('cms.seo', fn () => new SeoManager);
        $this->app->singleton(\TheNguyen\CMS\Seo\CanonicalHost::class);
        $this->app->singleton(\TheNguyen\CMS\Security\TrustedOrigin::class);
        $this->app->alias('cms.seo', SeoManager::class);

        $this->app->singleton('cms.language', fn () => new LanguageManager);
        $this->app->alias('cms.language', LanguageManager::class);

        $this->app->singleton('cms.locale_preference', fn ($app) => new LocalePreferenceManager(
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.locale_preference', LocalePreferenceManager::class);

        // Localization Platform foundation. Read-only facades over the
        // existing language + locale-preference authorities; they introduce NO second
        // configuration or persistence store. Plugins consume these contracts and can
        // never override any global localization value they expose.
        $this->app->singleton('cms.localization.config', fn ($app) => new LanguageConfiguration(
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.localization.config', LanguageConfiguration::class);
        $this->app->bind(LanguageConfigurationContract::class, 'cms.localization.config');

        $this->app->singleton('cms.localization.public_locale', fn ($app) => new PublicLocaleContext(
            $app->make('cms.language'),
            $app->make('cms.locale_preference'),
        ));
        $this->app->alias('cms.localization.public_locale', PublicLocaleContext::class);
        $this->app->bind(PublicLocaleContextContract::class, 'cms.localization.public_locale');

        // The ONE request-scoped authority for the current
        // frontend resource, plus the single factory that turns it into a
        // LocalizationContext. REQUEST-SCOPED so state never leaks across requests,
        // queue jobs, Octane requests, or tests. SEO/switcher/canonical/hreflang
        // consume these; none reconstruct the current resource independently.
        $this->app->scoped('cms.localization.current_resource', fn () => new CurrentResourceContext);
        $this->app->alias('cms.localization.current_resource', CurrentResourceContext::class);

        $this->app->scoped('cms.localization.context_factory', fn ($app) => new CurrentLocalizationContextFactory(
            $app->make('cms.localization.current_resource'),
        ));
        $this->app->alias('cms.localization.context_factory', CurrentLocalizationContextFactory::class);

        // The render-boundary writer. The controller / render pipeline
        // publishes the current resource through this (SEO never does).
        // REQUEST-SCOPED so it always writes the current request's authority.
        $this->app->scoped('cms.localization.current_resource_publisher', fn ($app) => new CurrentResourcePublisher(
            $app->make('cms.localization.current_resource'),
        ));
        $this->app->alias('cms.localization.current_resource_publisher', CurrentResourcePublisher::class);

        // The ONE canonical locale transition runtime (cms.locale.switch).
        // Single authority for changing the public locale: validate → resolve
        // safe redirect → persist preference → refresh current locale → emit
        // LocaleChanged. Plugins request a change here; they never implement it.
        $this->app->singleton('cms.localization.transition', fn ($app) => new \TheNguyen\CMS\Localization\LocaleTransition(
            $app->make(\TheNguyen\CMS\Services\LanguageManager::class),
            $app->make(\TheNguyen\CMS\Services\LocalePreferenceManager::class),
            $app->make(\TheNguyen\CMS\Localization\SafeInternalRedirect::class),
            $app->make(\Illuminate\Contracts\Events\Dispatcher::class),
        ));
        $this->app->alias('cms.localization.transition', \TheNguyen\CMS\Localization\LocaleTransition::class);

        // The single URL builder + the Core-owned routing strategies.
        $this->app->singleton('cms.localization.url_generator', fn ($app) => new LocalizedUrlGenerator(
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.localization.url_generator', LocalizedUrlGenerator::class);

        // P6.1 — the Route Dictionary persistence store (a PHP array file; read ONCE at boot,
        // never during a request). Storage only — no Runtime projection.
        $this->app->singleton(
            \TheNguyen\CMS\Localization\Dictionary\Persistence\RouteDictionaryStoreInterface::class,
            fn () => new \TheNguyen\CMS\Localization\Dictionary\Persistence\ArrayFileRouteDictionaryStore(
                (string) config('cms.route_dictionary_path', config_path('cms-route-dictionary.php')),
            ),
        );

        // P6.3 — the boot-time collection point for plugin-contributed Dictionary sources.
        // Plugins register a RouteDictionarySourceInterface here during their provider boot
        // (ExtensionManager registers all plugin providers BEFORE any plugin routes load, so the
        // set is complete before the Dictionary is first composed). The Runtime never sees it.
        // Plugin-code registrations are identity-checked.
        $this->app->singleton(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class, fn ($app) => new \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry(
            new \TheNguyen\CMS\Content\Extension\CallSitePlugin($app->make('cms.extension_identity'), [
                (new \ReflectionClass(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class))->getFileName(),
            ]),
        ));

        // The single Dictionary finalization point. Early
        // consumers (host search routes) defer dictionary-generated routes here.
        $this->app->singleton('cms.localized_routes', fn ($app) => new \TheNguyen\CMS\Localization\Routing\LocalizedRouteRegistrar(
            $app->make(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class),
        ));
        $this->app->alias('cms.localized_routes', \TheNguyen\CMS\Localization\Routing\LocalizedRouteRegistrar::class);

        // P6.2/P6.3 — the build-time composer: merges all Dictionary sources into one canonical
        // payload. The persistence store is the base (lowest-priority) source; plugin sources
        // (from the registry above) merge on top by the frozen (priority, id) precedence.
        // Composition happens once at boot — never during a request.
        // Plugin sources pass Core's policy first; a refused
        // source contributes nothing (both parties of a plugin collision are refused).
        $this->app->singleton(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer::class, fn ($app) => new \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer(
            self::acceptedDictionarySources($app),
        ));

        // P5H.1/P5H.1B/P6.1/P6.2 — the Route Segment Dictionary, built ONCE from the composed
        // sources via the loader (validation + collision-check at construction). The single source
        // of localized static route segments; resolvers, reverse route generation, the sitemap,
        // and the base-segment redirect consume it — none of them know it is composed/persisted.
        $this->app->singleton('cms.localization.dictionary', fn ($app) => (new \TheNguyen\CMS\Localization\Dictionary\Persistence\RouteDictionaryLoader(
            $app->make(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer::class),
        ))->load());
        $this->app->alias('cms.localization.dictionary', \TheNguyen\CMS\Localization\Dictionary\RouteSegmentDictionary::class);

        // P6.4 — the Project Dictionary administration service. A CONSUMER of the Runtime: it reads
        // the persisted store, validates edits via the frozen composer/loader, saves through the
        // store, and rebuilds the immutable Dictionary. Never part of the Runtime.
        $this->app->singleton(\TheNguyen\CMS\Localization\Dictionary\Administration\RouteDictionaryManager::class, fn ($app) => new \TheNguyen\CMS\Localization\Dictionary\Administration\RouteDictionaryManager(
            $app->make(\TheNguyen\CMS\Localization\Dictionary\Persistence\RouteDictionaryStoreInterface::class),
            $app->make(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class),
            $app,
            (string) config('cms.route_dictionary_path', config_path('cms-route-dictionary.php')),
        ));

        $this->app->singleton('cms.localization.strategies', function ($app) {
            $registry = new LocalizationStrategyRegistry;
            $config = $app->make('cms.localization.config');
            $generator = $app->make('cms.localization.url_generator');

            $registry->register(new PrefixLocalizationStrategy($config, $generator));
            $registry->register(new SessionLocalizationStrategy($config, $generator, $app->make('cms.locale_preference')));

            return $registry;
        });
        $this->app->alias('cms.localization.strategies', LocalizationStrategyRegistry::class);

        // The active strategy, resolved fresh from the configured `language.routing_strategy`
        // (fail-closed on an unknown key). Bound (not singleton) so a settings change is
        // reflected without rebinding.
        $this->app->bind(LocalizationStrategyContract::class, fn ($app) => $app->make('cms.localization.strategies')
            ->active($app->make('cms.localization.config')->routingStrategy()));

        // The localized-resource resolver registry, seeded with the built-in Core
        // resolvers. Core resources register through the SAME abstraction as plugins; plugins add
        // their resolvers to this singleton during boot. Duplicate keys fail fast.
        $this->app->singleton('cms.localization.resolvers', function ($app) {
            $registry = new LocalizedResourceResolverRegistry;
            $permalinks = $app->make('cms.permalink');

            $registry->register(new HomeResolver);
            $registry->register(new PageResolver($permalinks));
            $registry->register(new PostResolver($permalinks));
            $registry->register(new CategoryResolver($permalinks));
            $registry->register(new TagResolver($permalinks));

            return $registry;
        });
        $this->app->alias('cms.localization.resolvers', LocalizedResourceResolverRegistry::class);

        // The single switch-target authority consumed by language_switcher() + SeoManager.
        $this->app->singleton('cms.localization.switch_targets', fn ($app) => new LocaleSwitchTargetService(
            $app->make('cms.localization.config'),
            $app->make('cms.localization.resolvers'),
            $app->make('cms.localization.public_locale'),
            $app->make('cms.localization.dictionary'),
            $app,
        ));
        $this->app->alias('cms.localization.switch_targets', LocaleSwitchTargetService::class);

        // The ONE canonical resource→public-URL application
        // service. content_url()/term_url()/menu/sitemap/widgets/EditorUrls and
        // the Preview + SEO services all resolve a localized public URL through
        // here, so there is exactly one slug/route/prefix policy. It composes the
        // frozen platform (resolvers + url_generator) and owns no policy itself.
        $this->app->singleton('cms.localization.content_url', fn ($app) => new LocalizedContentUrlService(
            $app->make('cms.localization.resolvers'),
            $app->make('cms.localization.url_generator'),
            $app->make('cms.localization.config'),
        ));
        $this->app->alias('cms.localization.content_url', LocalizedContentUrlService::class);

        // The ONE locale-aware Preview URL producer for the
        // Page/Post editor launcher + list tables. It delegates localized route
        // construction to the canonical content-URL service and signed preview
        // identity to the PreviewManager; it owns no localization policy.
        $this->app->singleton('cms.preview_url', fn ($app) => new PreviewUrlService(
            $app->make('cms.localization.content_url'),
            $app->make('cms.localization.config'),
            $app->make('cms.preview'),
        ));
        $this->app->alias('cms.preview_url', PreviewUrlService::class);

        $this->app->singleton('cms.permalink', fn () => new PermalinkManager);
        $this->app->alias('cms.permalink', PermalinkManager::class);

        // Users / Roles / Permissions Core (v1.0.0-beta.3).
        $this->app->singleton('cms.permission', fn () => new PermissionManager);
        // Shared security audit writer.
        $this->app->singleton('cms.security_audit', fn () => new \TheNguyen\CMS\Security\SecurityAudit);
        $this->app->alias('cms.security_audit', \TheNguyen\CMS\Security\SecurityAudit::class);
        $this->app->singleton(\TheNguyen\CMS\Security\LifecycleJournal::class, fn ($app) => new \TheNguyen\CMS\Security\LifecycleJournal($app->make('cms.security_audit')));
        // Protected-role authority.
        $this->app->singleton(\TheNguyen\CMS\Security\Identity\PrivilegedIdentityService::class, fn ($app) => new \TheNguyen\CMS\Security\Identity\PrivilegedIdentityService($app->make('cms.security_audit')));
        // Role definitions are changed only through this authority.
        $this->app->singleton(\TheNguyen\CMS\Security\Rbac\RoleDefinitionService::class, fn ($app) => new \TheNguyen\CMS\Security\Rbac\RoleDefinitionService($app->make('cms.security_audit'), $app->make('cms.permission')));
        $this->app->alias('cms.permission', PermissionManager::class);

        // Account Profile Field Engine registry.
        // In-memory definition registry; persistence is explicit via reconcile().
        $this->app->singleton('cms.user_profile_fields', fn () => new \TheNguyen\CMS\Profile\UserProfileFieldRegistry);
        $this->app->alias('cms.user_profile_fields', \TheNguyen\CMS\Profile\UserProfileFieldRegistry::class);

        // Account Profile value engine: the single
        // privacy-aware read/write authority. Every access enforces per-field
        // visibility/editability here — there is no raw bypass path.
        $this->app->singleton('cms.user_profile', fn () => new \TheNguyen\CMS\Profile\UserProfileManager(
            new \TheNguyen\CMS\Profile\ProfileValueCaster,
        ));
        $this->app->alias('cms.user_profile', \TheNguyen\CMS\Profile\UserProfileManager::class);

        // Account Profile Field Builder admin write authority (P2). Audited,
        // transactional, permission-enforced; the only supported admin path for
        // mutating field/group definitions (never touches users' private values).
        $this->app->singleton('cms.user_profile_fields.admin', fn ($app) => new \TheNguyen\CMS\Profile\ProfileFieldAdminService(
            $app->make('cms.user_profile_fields'),
        ));
        $this->app->alias('cms.user_profile_fields.admin', \TheNguyen\CMS\Profile\ProfileFieldAdminService::class);

        // Public profile read API: always-public,
        // consent-gated projection for content renderers. Stateless.
        $this->app->singleton('cms.public_profile', fn () => new \TheNguyen\CMS\Profile\PublicProfileProvider);
        $this->app->alias('cms.public_profile', \TheNguyen\CMS\Profile\PublicProfileProvider::class);

        // Maintenance Mode Core (v1.0.0-beta.4).
        $this->app->singleton('cms.maintenance', fn () => new MaintenanceManager);
        $this->app->alias('cms.maintenance', MaintenanceManager::class);

        // Web Installer Core (v1.0.0-beta.6).
        // First-run environment bootstrap authorities: the
        // ephemeral pre-install key + the atomic .env writer. Registered as
        // singletons so the installer resolves one instance per request (and tests
        // can override the writer to inject an atomic-move failure).
        $this->app->singleton(\TheNguyen\CMS\Services\InstallerBootstrapKey::class);
        $this->app->singleton(\TheNguyen\CMS\Services\AtomicEnvWriter::class);
        $this->app->singleton('cms.installer', fn () => new InstallerManager);
        $this->app->alias('cms.installer', InstallerManager::class);

        // Manual Core Upgrade orchestrator. The single
        // `cms.upgrade` authority: durable state + lock + backup + apply/recovery.
        $this->app->singleton('cms.upgrade', function () {
            // An older package's CLI bridge loads ITS engine before booting this site: refuse one that would
            // not keep the installed security baseline before it can change anything.
            if (! \defined(\TheNguyen\CMS\Upgrade\UpgradeManager::class.'::ENFORCES_SECURITY_BASELINE')) {
                $refusal = 'This upgrade engine predates security baselines and cannot upgrade a security-patched Core. Use the upgrade bridge of a package that keeps the installed security fixes.';
                if (PHP_SAPI === 'cli') {
                    // A bridge script resolves this at its top level: a rendered exception would still exit 0.
                    fwrite(STDERR, 'REFUSED: '.$refusal.PHP_EOL);
                    exit(1);
                }
                throw new \RuntimeException($refusal);
            }

            return new \TheNguyen\CMS\Upgrade\UpgradeManager;
        });
        $this->app->alias('cms.upgrade', \TheNguyen\CMS\Upgrade\UpgradeManager::class);

        // Remote update layer. The `cms.update` facade: HTTPS
        // discovery + secure download + verification + verified handoff into the
        // `cms.upgrade` engine above. Read-only discovery only from the admin;
        // it never applies an upgrade.
        $this->app->singleton('cms.update', fn () => new \TheNguyen\CMS\Update\UpdateService);
        $this->app->alias('cms.update', \TheNguyen\CMS\Update\UpdateService::class);

        // Extension Translation Framework (v1.0.0-beta.5): JSON interface
        // translations for core + active theme + active plugins.
        $this->app->singleton('cms.extension_translation', fn ($app) => new ExtensionTranslationManager(
            $app->make('cms.language'),
            $app->make('cms.theme'),
            $app->make('cms.extension'),
        ));
        $this->app->alias('cms.extension_translation', ExtensionTranslationManager::class);

        // Extension Framework Core (orchestrates themes + plugins).
        $this->app->singleton('cms.extension', fn ($app) => new ExtensionManager($app->make('cms.theme')));
        // Fault Isolation: Core-owned extension identity from the installed release manifest (NF-3).
        $this->app->singleton('cms.core_owned_extensions', fn ($app) => new \TheNguyen\CMS\FaultIsolation\CoreOwnedExtensions($app->basePath()));
        $this->app->alias('cms.extension', ExtensionManager::class);

        // Generic opt-in plugin public-asset provisioning (v1.0.0). Reusable by ANY plugin; holds no
        // plugin-specific logic. Copies a plugin's declared built assets into public/vendor/<slug>.
        $this->app->singleton('cms.plugin_asset_publisher', fn () => new PluginAssetPublisher);
        $this->app->alias('cms.plugin_asset_publisher', PluginAssetPublisher::class);

        // Filesystem operations of the staged (rollback-safe) extension install transaction.
        $this->app->singleton('cms.extension_install_fs', fn () => new ExtensionInstallFilesystem);
        $this->app->alias('cms.extension_install_fs', ExtensionInstallFilesystem::class);

        // Package trust gate for manual installs. Lazy: constructed only
        // when the installer is resolved; no boot, request or frontend work.
        $this->app->singleton('cms.package_trust_gate', fn () => new \TheNguyen\CMS\PackageTrust\ManualInstallTrustGate);

        // Theme/Plugin ZIP Installer (v1.0.0-beta.2).
        $this->app->singleton('cms.extension_installer', fn ($app) => new ExtensionInstaller(
            $app->make('cms.extension'),
            $app->make('cms.theme'),
            $app->make('cms.plugin_asset_publisher'),
            $app->make('cms.extension_install_fs'),
            $app->make('cms.package_trust_gate'),
        ));
        $this->app->alias('cms.extension_installer', ExtensionInstaller::class);

        // Plugin lifecycle: installs a plugin's database on activation, keeps
        // dashboards safe when a plugin is not installed, and provides the
        // architectural seams for future upgrade/uninstall flows.
        $this->app->singleton('cms.plugin_database', fn ($app) => new PluginDatabaseManager(
            $app->make('migrator'),
        ));
        $this->app->alias('cms.plugin_database', PluginDatabaseManager::class);

        $this->app->singleton('cms.plugin_installation_guard', fn ($app) => new PluginInstallationGuard(
            $app->make('cms.extension'),
            $app->make('cms.plugin_database'),
        ));
        $this->app->alias('cms.plugin_installation_guard', PluginInstallationGuard::class);

        // Plugin `requires` authority: one
        // evaluator for activation, deactivation, uninstall, boot order and install.
        $this->app->singleton('cms.plugin_dependencies', fn () => new PluginDependencyResolver);
        $this->app->alias('cms.plugin_dependencies', PluginDependencyResolver::class);

        $this->app->singleton('cms.plugin_lifecycle', fn ($app) => new PluginLifecycleManager(
            $app->make('cms.extension'),
            $app->make('cms.plugin_database'),
            $app->make('cms.plugin_installation_guard'),
            $app->make('cms.plugin_dependencies'),
        ));
        $this->app->alias('cms.plugin_lifecycle', PluginLifecycleManager::class);

        // Section engine (theme-architecture 13/14/17/18): SectionRegistry +
        // ComponentRegistry are the core catalogs; SectionResolver turns a
        // pagebuilder/06 document into typed ViewModels; PresetRepository reads
        // preset blueprints; HomepageResolver selects the active layout.
        // The section catalog passes through the generic `cms.sections.schema`
        // filter so an extension can add settings/fields (e.g. a new data source
        // option) without core knowing about it. Resolved lazily (after boot), so
        // plugin filters are registered by the time it runs; with no listeners the
        // schema is returned unchanged (core behavior preserved).
        $this->app->singleton('cms.section_registry', function () {
            $schema = (array) config('cms-sections', []);

            if (function_exists('apply_filters')) {
                $filtered = apply_filters('cms.sections.schema', $schema);
                $schema = is_array($filtered) ? $filtered : $schema;
            }

            return new SectionRegistry($schema);
        });
        $this->app->alias('cms.section_registry', SectionRegistry::class);

        $this->app->singleton('cms.component_registry', fn () => new ComponentRegistry(
            (array) config('cms-components', []),
        ));
        $this->app->alias('cms.component_registry', ComponentRegistry::class);

        $this->app->singleton('cms.section_field_localizer', fn ($app) => new SectionFieldLocalizer(
            $app->make('cms.section_registry'),
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.section_field_localizer', SectionFieldLocalizer::class);

        $this->app->singleton('cms.section_data', fn ($app) => new SectionDataProvider(
            $app->make('cms.theme'),
            $app->make(RelatedContentSelector::class),
        ));
        $this->app->alias('cms.section_data', SectionDataProvider::class);

        $this->app->singleton('cms.section_resolver', fn ($app) => new SectionResolver(
            $app->make('cms.section_registry'),
            $app->make('cms.media'),
            $app->make('cms.section_field_localizer'),
            $app->make('cms.section_data'),
        ));
        $this->app->alias('cms.section_resolver', SectionResolver::class);

        // Secure post-detail presentation resolvers. Each is an
        // additive, independently testable contract (Option B). The related
        // selector is shared with the Page Builder related source above.
        $this->app->singleton(RelatedContentSelector::class);
        $this->app->singleton(PostTaxonomyProjector::class);
        $this->app->singleton(PostBreadcrumbResolver::class, fn ($app) => new DefaultPostBreadcrumbResolver(
            $app->make('cms.language'),
            $app->make(PostTaxonomyProjector::class),
        ));
        $this->app->singleton(AdjacentPostResolver::class, DefaultAdjacentPostResolver::class);
        $this->app->singleton(PublicAuthorResolver::class, DefaultPublicAuthorResolver::class);
        $this->app->singleton(RelatedPostResolver::class, fn ($app) => new DefaultRelatedPostResolver(
            $app->make(RelatedContentSelector::class),
            $app->make(PostTaxonomyProjector::class),
        ));

        $this->app->singleton('cms.preset', fn ($app) => new PresetRepository($app->make('cms.theme')));
        $this->app->alias('cms.preset', PresetRepository::class);

        $this->app->singleton('cms.homepage', fn ($app) => new HomepageResolver(
            $app->make('cms.theme'),
            $app->make('cms.preset'),
            $app->make('cms.section_resolver'),
            $app->make('cms.settings'),
        ));
        $this->app->alias('cms.homepage', HomepageResolver::class);

        // Layout Editor (theme-architecture 18 / pagebuilder/06): the reusable
        // homepage-layout editing core used by every preset.
        $this->app->singleton('cms.layout_editor', fn ($app) => new LayoutEditor(
            $app->make('cms.settings'),
            $app->make('cms.preset'),
            $app->make('cms.section_registry'),
            $app->make('cms.section_resolver'),
            $app->make('cms.theme'),
            $app->make('cms.media'),
            $app->make('cms.section_field_localizer'),
        ));
        $this->app->alias('cms.layout_editor', LayoutEditor::class);

        // Generic Demo Importer (theme-architecture 16, generalized): discovers
        // and imports theme AND active-plugin demo packages.
        $this->app->singleton('cms.demo_menu_importer', fn ($app) => new DemoMenuImporter(
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.demo_menu_importer', DemoMenuImporter::class);

        // Demo pages importer: Core-owned writes for the Pages a
        // theme demo preset declares (incl. their page-template identifiers).
        $this->app->singleton('cms.demo_page_importer', fn ($app) => new DemoPageImporter(
            $app->make(ContentManager::class),
            $app->make('cms.language'),
            $app->make('cms.page_templates'),
        ));
        $this->app->alias('cms.demo_page_importer', DemoPageImporter::class);

        // EG-9 — native taxonomy/post importers + safe author resolver. Core owns
        // every write through TaxonomyManager/ContentManager; the theme ships only
        // declarative JSON.
        $this->app->singleton('cms.demo_author_resolver', fn ($app) => new \TheNguyen\CMS\Services\DemoAuthorResolver(
            $app->make('cms.permission'),
        ));
        $this->app->alias('cms.demo_author_resolver', \TheNguyen\CMS\Services\DemoAuthorResolver::class);

        $this->app->singleton('cms.demo_category_importer', fn ($app) => new \TheNguyen\CMS\Services\DemoCategoryImporter(
            $app->make(\TheNguyen\CMS\Services\TaxonomyManager::class),
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.demo_category_importer', \TheNguyen\CMS\Services\DemoCategoryImporter::class);

        $this->app->singleton('cms.demo_tag_importer', fn ($app) => new \TheNguyen\CMS\Services\DemoTagImporter(
            $app->make(\TheNguyen\CMS\Services\TaxonomyManager::class),
            $app->make('cms.language'),
        ));
        $this->app->alias('cms.demo_tag_importer', \TheNguyen\CMS\Services\DemoTagImporter::class);

        $this->app->singleton('cms.demo_post_importer', fn ($app) => new \TheNguyen\CMS\Services\DemoPostImporter(
            $app->make(ContentManager::class),
            $app->make('cms.language'),
            $app->make('cms.demo_author_resolver'),
        ));
        $this->app->alias('cms.demo_post_importer', \TheNguyen\CMS\Services\DemoPostImporter::class);

        $this->app->singleton('cms.demo_importer', fn ($app) => new DemoImporter(
            $app->make('cms.settings'),
            $app->make('cms.theme_option'),
            $app->make('cms.section_resolver'),
            $app->make('cms.media'),
            $app->make('cms.extension'),
            $app->make('cms.demo_menu_importer'),
            $app->make('cms.demo_page_importer'),
            $app->make('cms.demo_category_importer'),
            $app->make('cms.demo_tag_importer'),
            $app->make('cms.demo_post_importer'),
        ));
        $this->app->alias('cms.demo_importer', DemoImporter::class);
    }

    /**
     * Password-reset and email-verification mail links follow the locale of the
     * request that triggers them: a reset asked
     * for on /en/forgot-password links to /en/reset-password/{token}. Outside a
     * request (queue, CLI) the default locale applies, i.e. the unprefixed URL
     * Laravel generated before. Only Laravel's own notifications are affected;
     * the Filament admin reset uses its own notification and URL.
     *
     * Their origin is the trusted APP_URL origin, never the request
     * because both links carry a capability, so
     * a forged Host or forwarded header must not choose where the token or the
     * signature is sent. The SEO `CMS_CANONICAL_HOST=request` policy does not
     * apply. When APP_URL is unusable the guard cancels the mail (fail closed)
     * and logs the configuration problem.
     */
    /**
     * The public `uploads` disk, rooted at the
     * public uploads tree the media library already serves directly (CmsPath::uploads(),
     * default public/uploads) with URLs under <app.url>/uploads. Plugins publish public
     * files with Storage::disk('uploads')->put('<plugin-slug>/...') and need no
     * `storage:link`. Everything on it is web-accessible: never store private data there.
     *
     * Merged into config at register time (no I/O, no query), so `config:cache` keeps it;
     * a host-defined `uploads` disk wins. Laravel's `public` disk is left untouched.
     */
    private function registerUploadsDisk(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        if (is_array(config('filesystems.disks.uploads'))) {
            return;
        }

        config(['filesystems.disks.uploads' => [
            'driver' => 'local',
            'root' => CmsPath::uploads(),
            'url' => rtrim((string) config('app.url'), '/').'/uploads',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ]]);
    }

    private function registerLocalizedAuthNotificationUrls(): void
    {
        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(static fn ($user, string $token): string => app('cms.localized_route_url')->route('password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ], null, true, app(\TheNguyen\CMS\Security\TrustedOrigin::class)->urls()));

        \Illuminate\Auth\Notifications\VerifyEmail::createUrlUsing(static fn ($user): string => app('cms.localized_route_url')->temporarySigned(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'hash' => sha1((string) $user->getEmailForVerification())],
            null,
            app(\TheNguyen\CMS\Security\TrustedOrigin::class)->urls(),
        ));

        $this->app['events']->listen(
            \Illuminate\Notifications\Events\NotificationSending::class,
            [\TheNguyen\CMS\Security\SecurityLinkNotificationGuard::class, 'handle'],
        );
    }

    /**
     * @internal AR-1 §3.1 recovery-kit routes; Gate 004: behind the admin authentication steps like every admin page.
     */
    public function registerRecoveryKitRoutes(): void
    {
        $this->app['router']->middleware(['web', \TheNguyen\CMS\Http\Middleware\RequireAdminAuthentication::class])->prefix(trim((string) config('cms.admin_path', 'admin'), '/'))->group(static function (\Illuminate\Routing\Router $router): void {
            $router->get('recovery-kit', [\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryKitController::class, 'show'])->name('tncms.recovery_kit.show');
            $router->post('recovery-kit', [\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryKitController::class, 'issue'])->name('tncms.recovery_kit.issue');
            $router->post('recovery-kit/revoke', [\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryKitController::class, 'revoke'])->name('tncms.recovery_kit.revoke');
        });
    }

    /**
     * Livewire posts every component update to its own endpoint
     * (`web` only) and re-applies just the *persistent* middleware of the page's
     * original route. Core's locale and frontend account middleware are made
     * persistent, so a component on a `cms.locale` / `cms.auth` route (Core or
     * plugin) renders its updates in that route's locale and runs its actions
     * only for a signed-in, policy-valid session. The locale comes from the
     * page's own route (its {locale} segment), so each tab keeps its language.
     * Routes without these middleware are unaffected.
     */
    private function registerLivewirePersistentMiddleware(): void
    {
        if (! class_exists(\Livewire\Livewire::class)) {
            return;
        }

        \Livewire\Livewire::addPersistentMiddleware([
            \TheNguyen\CMS\Http\Middleware\ApplyPublicLocale::class,
            \TheNguyen\CMS\Http\Middleware\FrontendAuthenticate::class,
            \TheNguyen\CMS\Http\Middleware\EnforceFrontendSession::class,
            \TheNguyen\CMS\Http\Middleware\EnsureFrontendEmailVerified::class,
            \TheNguyen\CMS\Http\Middleware\RequirePermission::class,
            \TheNguyen\CMS\Http\Middleware\RequireRole::class,
        ]);
    }

    /**
     * Named limiters for /account/media, keyed by the signed-in user
     * (IP only as a fallback). Limits are read per request, so a setting change applies at once.
     * The 429 body follows the media API's JSON error contract.
     */
    private function registerFrontendMediaRateLimiters(): void
    {
        $key = static fn (\Illuminate\Http\Request $request): string => ($id = $request->user()?->getAuthIdentifier()) !== null
            ? 'u:'.$id
            : 'ip:'.$request->ip();
        $tooMany = static fn (\Illuminate\Http\Request $request, array $headers) => response()->json([
            'error' => ['code' => 'media_rate_limited', 'message' => __('Too many requests. Please slow down and try again shortly.')],
        ], 429, $headers + ['Cache-Control' => 'no-store, private']);

        \Illuminate\Support\Facades\RateLimiter::for('cms-frontend-media-upload', static fn (\Illuminate\Http\Request $request) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(\TheNguyen\CMS\Media\Frontend\FrontendMediaLimits::uploadsPerMinute())
                ->by('media-upload|'.$key($request))
                ->response($tooMany),
            // Many accounts from one client cannot multiply the per-user ceiling.
            \Illuminate\Cache\RateLimiting\Limit::perMinute(\TheNguyen\CMS\Media\Frontend\FrontendMediaLimits::ipUploadsPerMinute())
                ->by('media-upload-ip|'.$request->ip())
                ->response($tooMany),
        ]);
        \Illuminate\Support\Facades\RateLimiter::for('cms-frontend-media-delete', static fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(\TheNguyen\CMS\Media\Frontend\FrontendMediaLimits::deletesPerMinute())
            ->by('media-delete|'.$key($request))
            ->response($tooMany));
        \Illuminate\Support\Facades\RateLimiter::for('cms-frontend-media-list', static fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(\TheNguyen\CMS\Media\Frontend\FrontendMediaLimits::listPerMinute())
            ->by('media-list|'.$key($request))
            ->response($tooMany));
    }

    public function boot(): void
    {
        $this->publishes([
            self::CONFIG_PATH => config_path('cms.php'),
        ], 'cms-config');

        $this->ensureDirectoriesExist();

        // Settings request memo: a queue worker keeps this
        // singleton across jobs, so each job starts from the shared store. Only touches an
        // already-resolved manager; no work on HTTP requests.
        $this->app['events']->listen(\Illuminate\Queue\Events\JobProcessing::class, function (): void {
            if ($this->app->resolved('cms.settings')) {
                $this->app->make('cms.settings')->flushRequestMemo();
            }

            if ($this->app->resolved('cms.localization.content_url')) {
                $this->app->make('cms.localization.content_url')->flushTaxonomyTypes();
            }
        });

        // Term URL taxonomy-type memo follows taxonomy writes in this process.
        $flushTaxonomyTypes = function (): void {
            if ($this->app->resolved('cms.localization.content_url')) {
                $this->app->make('cms.localization.content_url')->flushTaxonomyTypes();
            }
        };
        \TheNguyen\CMS\Models\Taxonomy::saved($flushTaxonomyTypes);
        \TheNguyen\CMS\Models\Taxonomy::deleted($flushTaxonomyTypes);

        // Asset Registry (v1.0.0-beta.7.1.13.1): register no-output dependency
        // anchors so plugins/themes can depend on 'tncms.frontend'/'tncms.admin'
        // without a missing-dependency warning. DB-free; safe on a fresh boot.
        $assets = $this->app->make('cms.assets');
        $assets->registerMarker('tncms.frontend', 'frontend');
        $assets->registerMarker('tncms.admin', 'admin');

        // Account Profile Field Engine permissions.
        // Registered in-memory here (DB-free, like plugin permissions); persisted
        // when PermissionManager::syncDefaults() runs at install/seed. Value
        // cleanup on user deletion is handled by the DB FK ON DELETE CASCADE
        // (CLARIFICATION-003-REVISED) — no application pre-delete handler, so the
        // UserDeletionManager lean-path invariants are preserved.
        $permissions = $this->app->make('cms.permission');
        $permissions->register(\TheNguyen\CMS\Profile\UserProfileManager::PERM_MANAGE, 'Manage profile fields', 'Users', 'Create and edit user profile field definitions.');
        $permissions->register(\TheNguyen\CMS\Profile\UserProfileManager::PERM_VIEW_PRIVATE, 'View private profile fields', 'Users', "Read other users' owner/admin-visibility profile values.");
        $permissions->register(\TheNguyen\CMS\Profile\UserProfileManager::PERM_EDIT_OTHERS, 'Edit other users\' profile fields', 'Users', "Write other users' profile values.");

        // Trusted external scripts. A dedicated
        // permission, granted to NO role by default (super admins only, until an
        // administrator assigns it) and checked strictly (never fail-open).
        $permissions->register('trusted_scripts.manage', 'Approve trusted external scripts', 'Plugins', 'Review, approve and revoke third-party scripts declared by plugins.');

        // Pages that carried a trusted external script are never cached.
        // A no-op on every other response.
        (new \TheNguyen\CMS\Http\MiddlewareGroupRegistrar($this->app))->append('web', \TheNguyen\CMS\Http\Middleware\TrustedScriptCacheHeaders::class);

        // Sensitive (admin/auth/account/Livewire/session-changing) responses carry the
        // full origin no-store contract.
        // Outermost in the group so it also sees redirects, 419 and rendered errors.
        // Both are registered through the HTTP Kernel so a plugin's Kernel group mutation
        // cannot drop them.
        (new \TheNguyen\CMS\Http\MiddlewareGroupRegistrar($this->app))->prepend('web', \TheNguyen\CMS\Http\Middleware\SensitiveResponseCacheHeaders::class);

        // Sessions established before a password,
        // e-mail or privileged role change of their user are invalidated. The admin
        // panel registers the same middleware in its own stack. Registered through the HTTP
        // Kernel like the two above: a Router-only entry is dropped as soon as an extension
        // uses the supported Kernel group API (appendMiddlewareToGroup / prependMiddlewareToGroup),
        // which would leave the `web` group, and with it /livewire/update, without session revocation.
        (new \TheNguyen\CMS\Http\MiddlewareGroupRegistrar($this->app))->append('web', \TheNguyen\CMS\Http\Middleware\EnforceSecurityRevision::class);
        // Canonical e-mail credential lookups.
        \Illuminate\Support\Facades\Auth::provider('tncms-eloquent', fn ($app, array $config) => new \TheNguyen\CMS\Security\Identity\CanonicalUserProvider($app['hash'], $config['model']));
        // Session guards enforce the remembered-authentication policy (built exactly as AuthManager::createSessionDriver).
        \Illuminate\Support\Facades\Auth::extend('session', static function ($app, string $name, array $config): \TheNguyen\CMS\Security\RememberPolicyGuard {
            $guard = new \TheNguyen\CMS\Security\RememberPolicyGuard(
                $name,
                $app['auth']->createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });
        // A guard resolved earlier in the boot would keep Laravel's plain guard (and skip the policy).
        if ($this->app->resolved('auth')) {
            $this->app['auth']->forgetGuards();
        }
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, static function (\Illuminate\Auth\Events\Login $event): void {
            try {
                if (app()->bound('request') && request()->hasSession()) {
                    // Gate 004: first and on its own, so a later failure can never keep completed steps.
                    \TheNguyen\CMS\Security\AdminAuth\AdminAuthGate::forget(request()->session());
                }
            } catch (\Throwable) {
                // No session (console guard).
            }

            try {
                if (app()->bound('request') && request()->hasSession()) {
                    \TheNguyen\CMS\Security\SecurityRevision::stamp(request()->session(), $event->user);
                }
            } catch (\Throwable) {
                // No session to stamp (console guard).
            }
        });

        // A queue worker is long-lived; every job
        // is a unit of work and resolves authority afresh.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, static function (): void {
            app('cms.permission')->flushResolutionCache();
        });

        // Mark every HTTP request (any route group,
        // admin included) for content-write actor binding and audit correlation.
        if ($this->app->bound(\Illuminate\Contracts\Http\Kernel::class)) {
            $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(\TheNguyen\CMS\Http\Middleware\MarkHttpRequest::class);

                // AR-2 L2 + L7: in a recovery-context process the pre-routing allowlist gate runs
                // first, before any route matching (Livewire, Filament and framework routes included).
                if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::isHttp()) {
                    $kernel->prependMiddleware(\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryGate::class);
                }
            }
        }

        // AR-2 L3: the matched route name and controller action must equal an allowlist row.
        if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::isHttp()) {
            $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class, static function (\Illuminate\Routing\Events\RouteMatched $event): void {
                $name = (string) $event->route->getName();
                $row = \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryRoutes::ROUTES[$name] ?? null;

                if ($row === null || $event->request->attributes->get('tncms_recovery_route') !== $name
                    || $event->route->getActionName() !== \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryController::class.'@'.$row[2]) {
                    // An HTTP 503 (not a prepared response): every renderer, including the frontend error
                    // responder, answers it as 503 with the hardening headers and Core-only views.
                    throw new \Symfony\Component\HttpKernel\Exception\HttpException(503, 'Service unavailable', null, \TheNguyen\CMS\FaultIsolation\CoreFailurePage::HARDENING_HEADERS + ['Retry-After' => '60']);
                }
            });
        }

        // Trusted interactive component slots: attached by the Core
        // frontend and preview routes, opt-in for plugin routes via the alias.
        // Provider registration closes at the first matched route (boot only).
        $this->app['router']->aliasMiddleware('cms.trusted_slots', \TheNguyen\CMS\Http\Middleware\ResolveTrustedSlots::class);
        $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class, function (): void {
            $this->app->make('cms.trusted_components')->freeze();
            // Content write guards register during boot only.
            $this->app->make('cms.content.guards')->freeze();
        });

        // DB-free install check (marker/env only). When false — a fresh,
        // pre-install boot — every database-touching boot step is skipped so the
        // boot performs ZERO queries and cannot fail on an unmigrated database.
        // Installer and core (web.php) routes are always registered below.
        $installed = $this->cmsInstalled();

        // Zero-CLI install: before the CMS is installed, a fresh
        // shared-hosting extract has no APP_KEY, so cookie/session encryption would
        // throw on the first request and the /install wizard would be unreachable.
        // Prepend a key-bootstrap middleware to the "web" group so it runs ahead of
        // EncryptCookies. Registered ONLY while not installed — zero overhead after.
        if (! $installed) {
            // Order matters: after both prepends the key bootstrap runs FIRST (so
            // a redirect response can still set an encrypted session cookie), then
            // the friendly first-run redirect leads any non-installer request to
            // the wizard (§24).
            $webGroup = new \TheNguyen\CMS\Http\MiddlewareGroupRegistrar($this->app);
            $webGroup->prepend('web', \TheNguyen\CMS\Http\Middleware\RedirectToInstaller::class);
            $webGroup->prepend('web', \TheNguyen\CMS\Http\Middleware\EnsureInstallerAppKey::class);
        }

        // The "theme::" Blade namespace is filesystem-only and must resolve even
        // before the CMS is installed (fresh boot, or the test harness before
        // migrations run) so the frontend can render the default theme. This is
        // DB-free (zero queries). Once installed, registerThemeViews() layers the
        // DB-resolved active theme on top.
        // A recovery context registers no `theme::` namespace and runs no theme code (§7.1).
        $recovery = \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active();

        if (! $recovery) {
            $this->app->make('cms.theme')->registerViewNamespace();
        }

        if ($installed && ! $recovery) {
            $this->registerThemeViews();
        }

        // Register the built-in widget types + core areas in memory (no DB) so
        // they are available regardless of install state; plugin widgets then
        // register during loadRoutes() (bootExtensions), and the active theme's
        // widgets/areas are registered + synced afterwards.
        $this->registerCoreWidgets();
        $this->registerBuiltInShortcodes();
        $this->registerCoreHookDefinitions();
        $this->registerCorePreviewTypes();
        $this->registerScriptSettingsRendering();
        $this->registerPageTitleFormField();

        $this->loadRoutes($installed);

        if ($installed && ! $recovery) {
            $this->registerExtensionTranslations();
            $this->registerThemeWidgets();
            $this->registerThemeManifestAssets();
            $this->registerThemeCustomCss();

            // Core Mail Platform: bridge persisted mail settings into Laravel Mail once, at
            // boot (guarded; no-op when mail settings are disabled/invalid).
            $this->app->make(\TheNguyen\CMS\Mail\MailConfigurationBridge::class)->apply();

            $this->ensureUploadsGuardOncePerVersion();
        }

        $this->loadMigrationsFrom(self::MIGRATIONS_PATH);

        // Package-owned admin views (the Widgets page, etc.) under the "cms"
        // namespace, so cms-core Filament pages travel with the package
        // (v1.0.0-beta.7.1).
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'cms');

        $this->registerCommands();
        $this->registerPublicCacheInvalidation();
        $this->registerSitemapInvalidation();
    }

    /**
     * Register the generic page-title visibility toggle on the page admin form
     * (PB-FREE-LIBRARY-DESIGN-1-E-H1). Uses the core Admin Form Hook Bridge
     * (`cms.form.schema.page`) so no host/app resource is touched; the control is
     * inserted immediately after the editing-language selector. Guarded so a
     * missing hook layer (isolated unit tests) degrades to a no-op, and DB-free
     * so it is safe to register on every boot regardless of install state.
     */
    private function registerPageTitleFormField(): void
    {
        if (! function_exists('add_filter')) {
            return;
        }

        add_filter(
            'cms.form.schema.page',
            static function (mixed $components): array {
                $components = is_array($components) ? $components : [];

                return \TheNguyen\CMS\Filament\Forms\PageTitleVisibilityFormField::inject($components);
            },
            // After plugin panels that prepend top-level components (e.g. Page
            // Builder at 20/21); this filter reshapes the nested locale row.
            30,
            1,
        );
    }

    /**
     * "Is the CMS installed?" check for the boot hot path. Never throws.
     *
     * Fast path: a marker file or TN_CMS_INSTALLED env flag returns true with
     * ZERO database queries — the normal state for any installed site. Only when
     * both are absent does it fall back to a single guarded DB existence check,
     * which both supports sites installed without the web wizard and returns
     * false (skipping all DB-dependent boot steps) on a fresh, unmigrated, or
     * unreachable database instead of failing the boot.
     */
    /**
     * First boot of each Core version ensures the public uploads execution guard.
     *
     * An upgrade applied by an older engine (e.g. .41 → .42 through the web wizard) never runs this
     * release's finalisation, and an existing uploads tree is otherwise only guarded on the next media
     * write. Per request this costs one memoised settings read; the filesystem is touched only when the
     * recorded version differs. A customised guard is kept (UploadsGuard policy). The version is recorded
     * even when the guard cannot be written, so a read-only tree is reported once, not on every request.
     */
    private function ensureUploadsGuardOncePerVersion(): void
    {
        try {
            $settings = $this->app->make('cms.settings');
            if ($settings->get(self::UPLOADS_GUARD_VERSION_KEY) === \TheNguyen\CMS\Support\CmsInfo::VERSION) {
                return;
            }

            $this->app->make(\TheNguyen\CMS\Media\UploadsGuard::class)->ensureQuietly();
            $settings->set(self::UPLOADS_GUARD_VERSION_KEY, \TheNguyen\CMS\Support\CmsInfo::VERSION, 'string');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function cmsInstalled(): bool
    {
        try {
            return $this->app->make('cms.installer')->isInstalled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Invalidate the public content cache whenever a record that can change a
     * public URL, archive, or rendered page is written (v1.0.0-beta.6.3).
     *
     * Hooks the Eloquent saved/deleted events — the existing save flow — for
     * content, terms, their translations, slugs, menus, and settings (theme
     * activation and permalink/language settings all persist through Setting,
     * so they are covered here too). Each flush is a single cheap version bump;
     * see {@see PublicContentCacheManager::flush()}.
     */
    private function registerPublicCacheInvalidation(): void
    {
        // After commit, coalesced: a flush
        // inside the transaction let another request refill the cache with the
        // old committed data under the new version.
        $flush = static function (): void {
            try {
                app('cms.public_cache')->flushAfterCommit();
            } catch (\Throwable $e) {
                report($e);
            }
        };

        $models = [
            Content::class,
            ContentTranslation::class,
            Term::class,
            TermTranslation::class,
            Slug::class,
            Menu::class,
            MenuTranslation::class,
            MenuItem::class,
            MenuItemTranslation::class,
            Setting::class,
            SettingTranslation::class,
            // Widget Foundation (v1.0.0-beta.7): any change to a widget instance,
            // its translations, or an area can change rendered public output.
            WidgetModel::class,
            WidgetTranslation::class,
            WidgetArea::class,
        ];

        foreach ($models as $model) {
            $model::saved($flush);
            $model::deleted($flush);
        }
    }

    /**
     * Sitemap chunk boundaries depend only on which content and terms exist in
     * which locale, so only those models bump Core's sitemap version.
     * Children are rendered live and need no hook.
     */
    private function registerSitemapInvalidation(): void
    {
        $bump = static function (): void {
            try {
                app('cms.sitemap')->invalidateCore();
            } catch (\Throwable $e) {
                report($e);
            }
        };

        foreach ([Content::class, ContentTranslation::class, Term::class, TermTranslation::class] as $model) {
            $model::saved($bump);
            $model::deleted($bump);
        }

        // The page rendered at `/` is excluded from `pages`:
        // the settings that choose it re-partition Core the same way.
        $settingBump = static function (\TheNguyen\CMS\Models\Setting $setting) use ($bump): void {
            $key = ($setting->group !== null && $setting->group !== '' ? $setting->group.'.' : '').$setting->key;

            if (\TheNguyen\CMS\Content\Extension\FrontPage::isSelectionSetting($key)) {
                $bump();
            }
        };
        \TheNguyen\CMS\Models\Setting::saved($settingBump);
        \TheNguyen\CMS\Models\Setting::deleted($settingBump);
    }

    /**
     * Register the active theme + plugin JSON translation paths with Laravel's
     * translator. Runs after loadRoutes() (so active plugins are known) and is
     * best-effort — it never breaks boot.
     */
    private function registerExtensionTranslations(): void
    {
        try {
            $this->app->make('cms.extension_translation')->registerActiveTranslationPaths();
        } catch (\Throwable) {
            // Best-effort during boot.
        }
    }

    /**
     * Boot every eligible active plugin (PSR-4 autoload, providers, routes, views,
     * migrations). Runs between the core web routes and the frontend catch-all
     * so plugin routes take precedence. Ineligible plugins run no code (Phase 2);
     * a Throwable from extension code taints the process and propagates: no
     * catch-and-continue (Fault Isolation §3.2), the request answers the Core 503.
     */
    private function bootExtensions(): void
    {
        $this->app->make('cms.extension')->bootActivePlugins();

        // NF-7g: the recovery prefix is reserved in the normal context, also against routes providers
        // register in boot() (which runs after this point).
        $this->app->booted(function (): void {
            $this->app->make('cms.extension')->refuseReservedRecoveryRoutes();
        });

        // P07-NEW-003: a route added after that sweep (a later booted callback, or at request time) must not serve
        // the reserved prefix in the normal context either; refused when it is matched, before any dispatch.
        if (! \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active()) {
            $this->app['events']->listen(\Illuminate\Routing\Events\RouteMatched::class, static function (\Illuminate\Routing\Events\RouteMatched $event): void {
                $prefix = \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::ROUTE_PREFIX;

                // The route's own URI and the requested path: a plugin parameter or catch-all route must not answer
                // under the prefix either (no route is served there in the normal context).
                foreach ([$event->route->uri(), rawurldecode($event->request->getPathInfo())] as $path) {
                    $path = strtolower(trim($path, '/'));

                    if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                        throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
                    }
                }
            });
        }

        // Persist permission definitions of plugins activated / re-installed on
        // a previous request, now that their providers have registered them.
        // Never grants or removes a role.
        $this->app->booted(function (): void {
            try {
                $this->app->make('cms.plugin_lifecycle')->syncPendingPermissions();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Register the active theme's "theme::" Blade namespace (with default
     * theme fallback). Wrapped so a missing/broken theme never breaks boot.
     */
    private function registerThemeViews(): void
    {
        try {
            $this->app->make('cms.theme')->registerViews();
        } catch (\Throwable) {
            // Theme view registration is best-effort during boot.
        }
    }

    /**
     * The core widget areas (sidebars/slots) every site exposes. Themes and
     * plugins may register more. See WidgetManager + CMS_GUIDE §Widgets.
     */
    private const CORE_WIDGET_AREAS = [
        ['slug' => 'sidebar-blog', 'name' => 'Blog Sidebar'],
        ['slug' => 'sidebar-page', 'name' => 'Page Sidebar'],
        ['slug' => 'footer-1', 'name' => 'Footer 1'],
        ['slug' => 'footer-2', 'name' => 'Footer 2'],
        ['slug' => 'footer-3', 'name' => 'Footer 3'],
        ['slug' => 'before-footer', 'name' => 'Before Footer'],
        ['slug' => 'after-post', 'name' => 'After Post'],
        // Mega-menu panel areas (Phase 11C) — a menu item with display=mega and
        // mega_source=widget_area can render one of these inside its panel.
        ['slug' => 'menu.topics', 'name' => 'Mega Menu: Topics'],
        ['slug' => 'menu.resources', 'name' => 'Mega Menu: Resources'],
        ['slug' => 'menu.products', 'name' => 'Mega Menu: Products'],
    ];

    /**
     * Register the built-in widget types and the core widget areas (in-memory).
     * Pure registry work — no database — so it is always safe to run on boot.
     * Never breaks boot.
     */
    private function registerCoreWidgets(): void
    {
        try {
            /** @var WidgetManager $widgets */
            $widgets = $this->app->make('cms.widget');

            $widgets->register(TextWidget::class);
            $widgets->register(HtmlWidget::class);
            $widgets->register(RecentPostsWidget::class);
            $widgets->register(CategoriesWidget::class);

            foreach (self::CORE_WIDGET_AREAS as $i => $area) {
                $widgets->registerArea($area['slug'], $area['name'], [
                    'source' => 'core',
                    'sort_order' => $i,
                ]);
            }

            // Core presets (v1.0.0-beta.7.1) — reusable bundles of built-in
            // widgets an admin can stamp into any area in one click.
            $widgets->registerPreset('blog-sidebar', [
                'name' => 'Blog Sidebar',
                'widgets' => [
                    ['type' => 'categories'],
                    ['type' => 'recent-posts'],
                ],
            ]);
            $widgets->registerPreset('simple-footer', [
                'name' => 'Simple Footer',
                'widgets' => [
                    ['type' => 'text'],
                    ['type' => 'html'],
                ],
            ]);
        } catch (\Throwable) {
            // Widget registration is best-effort; never break application boot.
        }
    }

    /**
     * Register the minimal, safe built-in shortcodes (v1.0.0-beta.7.1.11):
     * [button], [year] and [site_name]. Pure registry work (no database), always
     * safe on boot. Built-ins sanitize their own output; see ShortcodeManager.
     */
    private function registerBuiltInShortcodes(): void
    {
        try {
            /** @var ShortcodeManager $shortcodes */
            $shortcodes = $this->app->make('cms.shortcodes');

            // [button url="…" target="_self|_blank"]Label[/button]
            $shortcodes->register('button', static function (array $attrs, ?string $content): string {
                $url = self::sanitizeShortcodeUrl((string) ($attrs['url'] ?? ($attrs['href'] ?? '')));
                $target = (($attrs['target'] ?? '_self') === '_blank') ? '_blank' : '_self';
                $label = trim((string) ($content ?? ''));
                $label = $label !== '' ? $label : (string) ($attrs['text'] ?? 'Read more');

                $rel = $target === '_blank' ? ' rel="noopener noreferrer"' : '';

                return sprintf(
                    '<a class="tn-shortcode-button" href="%s" target="%s"%s>%s</a>',
                    e($url),
                    e($target),
                    $rel,
                    e($label),
                );
            });

            // [year] -> current year.
            $shortcodes->register('year', static fn (): string => date('Y'));

            // [site_name] -> localized site name (falls back to the global setting
            // then the configured CMS name).
            $shortcodes->register('site_name', static function (): string {
                $name = setting_localized('general.site_name');

                if (! is_string($name) || $name === '') {
                    $name = settings('general.site_name', config('cms.name', 'TN CMS'));
                }

                return e((string) $name);
            });
        } catch (\Throwable) {
            // Built-in shortcode registration is best-effort; never break boot.
        }
    }

    /**
     * Wire admin-managed scripts.* settings into the ScriptManager at render
     * time (v1.0.0-beta.7.1.13.2). The Global Script Manager fires
     * cms.scripts.rendering_head / rendering_footer at the start of each render;
     * we register the configured settings there so they pass through the same
     * validation. Idempotent (ScriptManager de-duplicates by key); never breaks
     * boot or rendering.
     */
    private function registerScriptSettingsRendering(): void
    {
        try {
            $apply = function (): void {
                app('cms.script_settings')->apply();
            };

            add_action('cms.scripts.rendering_head', $apply);
            add_action('cms.scripts.rendering_footer', $apply);
        } catch (\Throwable) {
            // Best-effort wiring; the frontend must still render without it.
        }
    }

    /**
     * Register the admin-managed Theme Custom CSS into the Asset Registry at boot
     * (v1.0.0-beta.7.1.13.4). Inline styles are active on registration and the
     * registry filters by scope at render time, so registering both the
     * frontend- and admin-scoped CSS once here covers every render without a new
     * rendering hook. Best-effort; a failure must never break boot or rendering.
     */
    private function registerThemeCustomCss(): void
    {
        try {
            $this->app->make('cms.theme_custom_css')->apply($this->app->make('cms.assets'));
        } catch (\Throwable) {
            // Custom CSS is optional decoration; never break boot for it.
        }
    }

    /**
     * Register the active theme's declarative asset manifest (theme.json
     * "assets", EG-6 v1.0.0-beta.7.1.24) into the Asset Registry at boot. The
     * resolver produces an owner-aware, dependency-ordered plan (standalone or
     * child + parent chain); an invalid manifest registers nothing (fail closed).
     * Best-effort — a failure must never break boot or rendering.
     */
    private function registerThemeManifestAssets(): void
    {
        try {
            $slug = $this->app->make('cms.theme')->active()?->slug;

            if ($slug === null) {
                return;
            }

            $this->app->make('cms.theme_assets')->resolve($slug)
                ->applyTo($this->app->make('cms.assets'));
        } catch (\Throwable) {
            // Declarative theme assets are best-effort at boot.
        }
    }

    /**
     * Document the core action/filter hook points (v1.0.0-beta.7.1.11.1).
     *
     * Definitions are descriptive only — every hook fires with or without one.
     * They give plugin/theme authors (and future Developer Tools) a discoverable
     * catalogue of the extension surface. Best-effort; never breaks boot.
     */
    private function registerCoreHookDefinitions(): void
    {
        try {
            /** @var HookManager $hooks */
            $hooks = $this->app->make('cms.hooks');
            $since = \TheNguyen\CMS\Support\CmsInfo::VERSION;
            $content = \TheNguyen\CMS\Models\Content::class;
            $term = \TheNguyen\CMS\Models\Term::class;
            $media = \TheNguyen\CMS\Models\Media::class;
            $ctx = HookContext::class;

            $actions = [
                ['cms.content.saving', 'Fires before a content item (page/post) is persisted. Guard hook: a throwing listener refuses the save.', ['content' => $content, 'data' => 'array', 'context' => $ctx], 'Content'],
                ['cms.content.saved', 'Fires after a content item has been saved.', ['content' => $content, 'data' => 'array', 'context' => $ctx], 'Content'],
                ['cms.term.saving', 'Fires before a taxonomy term is persisted.', ['term' => $term, 'data' => 'array', 'context' => $ctx], 'Taxonomy'],
                ['cms.term.saved', 'Fires after a taxonomy term has been saved.', ['term' => $term, 'data' => 'array', 'context' => $ctx], 'Taxonomy'],
                ['cms.media.uploaded', 'Fires after a media file has been uploaded or imported into the library.', ['media' => $media, 'context' => $ctx], 'Media'],
                ['cms.post.rendered', 'Fires after a single post body has been rendered.', ['content' => $content, 'context' => $ctx], 'Rendering'],
                ['cms.page.rendered', 'Fires after a single page body has been rendered.', ['content' => $content, 'context' => $ctx], 'Rendering'],
                ['cms.theme.header', 'Theme placeholder rendered inside <body>, before the header.', [], 'Theme'],
                ['cms.theme.before_content', 'Theme placeholder rendered before the main content.', [], 'Theme'],
                ['cms.theme.after_content', 'Theme placeholder rendered after the main content.', [], 'Theme'],
                ['cms.theme.footer', 'Theme placeholder rendered before the closing </body>.', [], 'Theme'],
                // Plugin lifecycle (PluginLifecycleManager). Activation, deactivation and uninstall events fire;
                // the upgrade seams are not called by Core and are deliberately not catalogued.
                ['cms.plugin.before_activate', 'Fires before a plugin is activated, before its database schema is installed.', ['plugin' => \TheNguyen\CMS\Support\Plugin::class], 'Plugin'],
                ['cms.plugin.after_activate', 'Fires after a plugin has been activated.', ['plugin' => \TheNguyen\CMS\Support\Plugin::class], 'Plugin'],
                ['cms.plugin.before_deactivate', 'Fires before a plugin is deactivated.', ['plugin' => \TheNguyen\CMS\Support\Plugin::class], 'Plugin'],
                ['cms.plugin.after_deactivate', 'Fires after a plugin has been deactivated.', ['plugin' => \TheNguyen\CMS\Support\Plugin::class], 'Plugin'],
                ['cms.plugin.before_uninstall', 'Fires before an inactive plugin is uninstalled, before its own uninstaller runs and while its files still exist. purge_data is true when the operator asked to delete its data. Observers only: a throwing listener never blocks the uninstall (CORE-PLUGIN-DEPENDENCY-UNINSTALL-R1).', ['plugin' => \TheNguyen\CMS\Support\Plugin::class, 'purge_data' => 'bool'], 'Plugin'],
                ['cms.plugin.after_uninstall', 'Fires after a plugin directory has been removed. The plugin value was captured before removal; its code is gone, so only other extensions can listen (CORE-PLUGIN-DEPENDENCY-UNINSTALL-R1).', ['plugin' => \TheNguyen\CMS\Support\Plugin::class, 'purge_data' => 'bool'], 'Plugin'],
                ['cms.scripts.settings.loading', 'Fires before admin-managed scripts.* settings are registered into the Global Script Manager, letting plugins inject their own settings-managed scripts. Receives the target ScriptManager (v1.0.0-beta.7.1.13.3).', ['manager' => \TheNguyen\CMS\Services\ScriptManager::class], 'Scripts'],
            ];

            foreach ($actions as [$name, $description, $arguments, $group]) {
                $hooks->defineAction(HookDefinition::action($name, $description, $arguments, $since, 'core', $group));
            }

            $filters = [
                ['cms.content.title', 'Filters a content item title at render time.', ['title' => 'string', 'content' => $content, 'context' => $ctx], 'string', 'Content'],
                ['cms.content.excerpt', 'Filters a content item excerpt at render time.', ['excerpt' => '?string', 'content' => $content, 'context' => $ctx], '?string', 'Content'],
                ['cms.content.body', 'Filters the raw content body before shortcodes run.', ['body' => '?string', 'content' => $content, 'context' => $ctx], '?string', 'Content'],
                ['cms.content.before_shortcode', 'Filters the content body immediately before shortcode expansion.', ['body' => '?string', 'content' => $content, 'context' => $ctx], '?string', 'Content'],
                ['cms.content.after_shortcode', 'Filters the content body immediately after shortcode expansion.', ['body' => 'string', 'content' => $content, 'context' => $ctx], 'string', 'Content'],
                ['cms.shortcode.output', 'Filters a single shortcode\'s rendered output.', ['output' => 'string', 'tag' => 'string', 'attrs' => 'array', 'content' => '?string', 'context' => 'array', 'hook_context' => $ctx], 'string', 'Shortcode'],
                ['cms.menu.resolve', 'Resolves a render-ready menu tree for a frontend location that has no local menu. Return null to skip (renders empty); return an array of menu nodes to inject (e.g. a remote menu).', ['menu' => '?array', 'location' => 'string', 'locale' => '?string'], '?array', 'Menu'],
                ['cms.sections.schema', 'Filters the section catalog (type => settings/fields schema) before the SectionRegistry is built, so an extension can add settings or fields (e.g. a new data source option). Return the schema map unchanged to opt out.', ['schema' => 'array'], 'array', 'Section'],
                ['cms.section.data_source', 'Resolves repeater data for a section whose `data_source` is not a core mode (manual/placeholder/posts). Return null to fall through to authored content; return the injected repeater map (e.g. `["posts" => [...]]`) to render an extension source.', ['data' => '?array', 'sectionType' => 'string', 'mode' => 'string', 'settings' => 'array', 'locale' => '?string', 'currentPost' => '?Content'], '?array', 'Section'],
            ];

            foreach ($filters as [$name, $description, $arguments, $returnType, $group]) {
                $hooks->defineFilter(HookDefinition::filter($name, $description, $arguments, $returnType, $since, 'core', $group));
            }

            // Preview API lifecycle (v1.0.0-beta.7.1.12.1). Every preview callback
            // receives a PreviewContext as its final argument.
            $previewSince = '1.0.0-beta.7.1.12.1';
            $previewable = \TheNguyen\CMS\Contracts\Previewable::class;
            $pctx = \TheNguyen\CMS\Support\Preview\PreviewContext::class;

            $previewActions = [
                ['cms.preview.generating', 'Fires before a signed preview URL is generated.', ['previewable' => $previewable, 'options' => 'array']],
                ['cms.preview.generated', 'Fires after a signed preview URL has been generated.', ['url' => 'string', 'previewable' => $previewable, 'options' => 'array']],
                ['cms.preview.rendering', 'Fires before a resolved preview is rendered.', ['previewable' => $previewable, 'context' => $pctx]],
                ['cms.preview.rendered', 'Fires after a preview response has been built.', ['previewable' => $previewable, 'context' => $pctx]],
                ['cms.preview.denied', 'Fires when a preview request is denied (unknown type or require_login).', ['type' => 'string', 'key' => 'string|int', 'reason' => 'string', 'context' => $pctx]],
                ['cms.preview.expired', 'Fires when an expired preview URL is refused.', ['type' => 'string', 'key' => 'string|int', 'reason' => 'string', 'context' => $pctx]],
            ];

            foreach ($previewActions as [$name, $description, $arguments]) {
                $hooks->defineAction(HookDefinition::action($name, $description, $arguments, $previewSince, 'core', 'Preview'));
            }

            $previewFilters = [
                ['cms.preview.url', 'Filters the generated signed preview URL.', ['url' => 'string', 'previewable' => $previewable, 'options' => 'array'], 'string'],
                ['cms.preview.response', 'Filters the built preview response before headers are re-stamped.', ['response' => \Symfony\Component\HttpFoundation\Response::class, 'previewable' => $previewable, 'context' => $pctx], \Symfony\Component\HttpFoundation\Response::class],
                ['cms.preview.metadata', 'Filters the preview metadata array (plugins may add descriptive fields).', ['metadata' => 'array', 'previewable' => $previewable, 'options' => 'array'], 'array'],
                ['cms.preview.context', 'Filters the immutable PreviewContext before rendering.', ['context' => $pctx, 'previewable' => $previewable], $pctx],
            ];

            foreach ($previewFilters as [$name, $description, $arguments, $returnType]) {
                $hooks->defineFilter(HookDefinition::filter($name, $description, $arguments, $returnType, $previewSince, 'core', 'Preview'));
            }

            // Admin Form Hook Bridge + admin/lifecycle extensions
            // (v1.0.0-beta.7.1.12.2).
            $bridgeSince = '1.0.0-beta.7.1.12.2';
            $content = \TheNguyen\CMS\Models\Content::class;
            $media = \TheNguyen\CMS\Models\Media::class;
            $ctx = \TheNguyen\CMS\Support\Hooks\HookContext::class;

            // New lifecycle actions (existing saving/saved/uploaded remain).
            $lifecycleActions = [
                ['cms.content.deleting', 'Fires before a content record is deleted.', ['content' => $content, 'context' => $ctx], 'Content'],
                ['cms.content.deleted', 'Fires after a content record is deleted.', ['content' => $content, 'context' => $ctx], 'Content'],
                ['cms.media.uploading', 'Fires after validation, before a media file is written. Guard hook: a throwing listener refuses the upload.', ['file' => \Illuminate\Http\UploadedFile::class, 'context' => $ctx], 'Media'],
                ['cms.media.deleting', 'Fires before a media record is deleted.', ['media' => $media, 'context' => $ctx], 'Media'],
                ['cms.media.deleted', 'Fires after a media record is deleted.', ['media' => $media, 'context' => $ctx], 'Media'],
                ['cms.admin.assets', 'Echo admin head assets (style/script/meta). Rendered into the admin <head>.', [], 'Admin'],
            ];

            foreach ($lifecycleActions as [$name, $description, $arguments, $group]) {
                $hooks->defineAction(HookDefinition::action($name, $description, $arguments, $bridgeSince, 'core', $group));
            }

            // Admin form schema/region filters, base + TN CMS-owned aliases.
            $formArgs = ['components' => 'array', 'modelClass' => '?string', 'alias' => '?string', 'context' => 'array'];
            $formFilters = [['cms.form.schema', 'Filter a TN CMS admin form component array (all resources).']];
            $regionArgs = ['regions' => 'array', 'modelClass' => '?string', 'alias' => '?string', 'context' => 'array'];
            $regionFilters = [['cms.form.regions', 'Contribute extra full-width form regions (all resources).']];

            foreach (['post', 'page', 'term', 'media'] as $alias) {
                $formFilters[] = ["cms.form.schema.{$alias}", "Filter the {$alias} admin form component array."];
                $regionFilters[] = ["cms.form.regions.{$alias}", "Contribute extra full-width regions to the {$alias} form."];
            }

            foreach ($formFilters as [$name, $description]) {
                $hooks->defineFilter(HookDefinition::filter($name, $description, $formArgs, 'array', $bridgeSince, 'core', 'Admin Forms'));
            }

            foreach ($regionFilters as [$name, $description]) {
                $hooks->defineFilter(HookDefinition::filter($name, $description, $regionArgs, 'array', $bridgeSince, 'core', 'Admin Forms'));
            }

            // Admin panel filters.
            $hooks->defineFilter(HookDefinition::filter('cms.admin.navigation', 'Contribute extra admin navigation items (array of Filament NavigationItem).', ['items' => 'array'], 'array', $bridgeSince, 'core', 'Admin'));
            $hooks->defineFilter(HookDefinition::filter('cms.admin.dashboard.widgets', 'Filter the admin dashboard widget class list.', ['widgets' => 'array'], 'array', $bridgeSince, 'core', 'Admin'));

            // Account Foundation (v1.0.0-beta.7.1.15). Lifecycle actions carry the
            // affected User + a HookContext; the render-area actions (echoed via
            // render_hook in the account views) let plugins inject markup. Filters
            // let plugins extend the navigation, form data, and redirects. Core
            // owns identity/security/preferences only — plugins add their own
            // account sections (Orders/Addresses/Wishlist/…) through these.
            $accountSince = '1.0.0-beta.7.1.15';
            $user = \App\Models\User::class;

            $accountActions = [
                // Lifecycle.
                ['cms.account.profile.updating', 'Fires before a profile is saved.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.profile.updated', 'Fires after a profile has been saved.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.email.updating', 'Fires before the account email changes.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.email.updated', 'Fires after the account email has changed.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.password.updating', 'Fires before the account password changes.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.password.updated', 'Fires after the account password has changed.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.preferences.updating', 'Fires before locale/timezone preferences are saved.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.preferences.updated', 'Fires after locale/timezone preferences are saved.', ['user' => $user, 'context' => $ctx]],
                ['cms.account.sessions.invalidated', 'Fires after other sessions are logged out.', ['user' => $user, 'context' => $ctx]],
                // Render areas (echo markup into the account shell/pages).
                ['cms.account.before', 'Echo markup at the very top of every account page.', []],
                ['cms.account.after', 'Echo markup at the very bottom of every account page.', []],
                ['cms.account.sidebar.before', 'Echo markup above the account sidebar.', []],
                ['cms.account.sidebar.after', 'Echo markup below the account sidebar.', []],
                ['cms.account.navigation', 'Echo extra account navigation markup (below the core items).', []],
                ['cms.account.dashboard.before', 'Echo markup above the dashboard overview.', []],
                ['cms.account.dashboard.after', 'Echo markup below the dashboard overview.', []],
                ['cms.account.profile.after', 'Echo markup below the profile form.', []],
                ['cms.account.security.after', 'Echo markup below the security forms.', []],
                ['cms.account.preferences.after', 'Echo markup below the preferences form.', []],
            ];

            foreach ($accountActions as [$name, $description, $arguments]) {
                $hooks->defineAction(HookDefinition::action($name, $description, $arguments, $accountSince, 'core', 'Account'));
            }

            $accountFilters = [
                ['cms.account.navigation_items', 'Legacy: add plugin account navigation items (AccountNavItem or arrays). Output is validated; Core and registry items cannot be removed or replaced. Prefer cms.account.extensions.', ['items' => 'array', 'context' => $ctx], 'array'],
                ['cms.account.profile_data', 'Filter the validated profile payload before it is saved.', ['data' => 'array', 'context' => $ctx], 'array'],
                ['cms.account.preferences_data', 'Filter the validated preferences payload before it is saved.', ['data' => 'array', 'context' => $ctx], 'array'],
                ['cms.account.redirect_after_update', 'Filter the redirect target after an account update.', ['target' => 'string', 'context' => $ctx], 'string'],
            ];

            foreach ($accountFilters as [$name, $description, $arguments, $returnType]) {
                $hooks->defineFilter(HookDefinition::filter($name, $description, $arguments, $returnType, $accountSince, 'core', 'Account'));
            }
        } catch (\Throwable) {
            // Definition registration is best-effort; never break boot.
        }
    }

    /**
     * Register the core "cms.post" and "cms.page" previewable types with the
     * PreviewManager (v1.0.0-beta.7.1.12.1). The resolver loads a content record
     * by id (ANY status) with its translations; the renderer re-uses the SAME
     * frontend pipeline as the published page via
     * {@see \TheNguyen\CMS\Http\Controllers\FrontendController::renderPreviewable()}.
     *
     * Best-effort and fully guarded: if the preview binding is unavailable this
     * simply skips — no preview types, never a boot failure.
     */
    private function registerCorePreviewTypes(): void
    {
        try {
            if (! $this->app->bound('cms.preview')) {
                return;
            }

            /** @var PreviewManager $preview */
            $preview = $this->app->make('cms.preview');

            $resolver = static function (string $type): callable {
                return static function (string|int $key) use ($type): ?\TheNguyen\CMS\Models\Content {
                    return \TheNguyen\CMS\Models\Content::query()
                        ->where('type', $type)
                        ->with('translations')
                        ->find($key);
                };
            };

            $renderer = static function (\TheNguyen\CMS\Models\Content $content, $request) {
                $locale = is_string($request?->query('locale')) ? $request->query('locale') : null;

                return app(\TheNguyen\CMS\Http\Controllers\FrontendController::class)
                    ->renderPreviewable($content, $locale);
            };

            $version = '1.0.0-beta.7.1.12.1';

            $preview->register('cms.post', $resolver('post'), $renderer, ['label' => 'Posts', 'version' => $version]);
            $preview->register('cms.page', $resolver('page'), $renderer, ['label' => 'Pages', 'version' => $version]);
        } catch (\Throwable) {
            // Core preview registration is best-effort; never break boot.
        }
    }

    /**
     * Sanitize a shortcode URL to a safe value: only http(s), mailto, tel and
     * site-relative paths are allowed. Anything else (javascript:, data:, …)
     * collapses to '#', so a built-in shortcode can never emit an executable URL.
     */
    private static function sanitizeShortcodeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return '#';
        }

        // Relative paths and anchors are safe.
        if (str_starts_with($url, '/') || str_starts_with($url, '#') || str_starts_with($url, '?')) {
            return $url;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme === '') {
            // Schemeless like "example.com/path" — treat as relative-ish, safe.
            return $url;
        }

        return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true) ? $url : '#';
    }

    /**
     * Register the active theme's declared widgets + areas (from functions.php)
     * and mirror every registered area into cms_widget_areas. Runs only when the
     * CMS is installed (it touches the database). Never breaks boot.
     */
    private function registerThemeWidgets(): void
    {
        try {
            /** @var WidgetManager $widgets */
            $widgets = $this->app->make('cms.widget');

            $theme = $this->app->make('cms.theme')->active();

            if ($theme !== null) {
                $config = $this->app->make('cms.theme')->themeConfig($theme->slug);

                foreach ((array) ($config['widgets'] ?? []) as $class) {
                    if (is_string($class)) {
                        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('theme:'.$theme->slug, 'widgets');

                        try {
                            $widgets->register($class);
                        } catch (\Throwable $e) {
                            // A theme-declared widget class is theme code (Fault Isolation §3.2).
                            throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('theme:'.$theme->slug, 'widgets', $e);
                        } finally {
                            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
                        }
                    }
                }

                foreach ((array) ($config['widget_areas'] ?? []) as $area) {
                    if (is_array($area) && isset($area['slug'], $area['name'])
                        && is_string($area['slug']) && is_string($area['name'])) {
                        $widgets->registerArea($area['slug'], $area['name'], [
                            'description' => isset($area['description']) && is_string($area['description']) ? $area['description'] : null,
                            'source' => 'theme',
                            'source_slug' => $theme->slug,
                        ]);
                    }
                }
            }

            // Persist the in-memory area registry so the admin + render paths
            // have stable area ids to assign widgets to.
            $widgets->syncAreas();
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $e) {
            // Theme-originated: the process is tainted and serves no request.
            throw $e;
        } catch (\Throwable) {
            // Best-effort during boot (Core widget registry / area sync only).
        }
    }

    private function ensureDirectoriesExist(): void
    {
        $paths = [
            base_path('modules'),
            base_path('themes'),
            base_path('plugins'),
            CmsPath::uploads(),
            public_path('themes'),
            public_path('vendor/cms'),
        ];

        foreach ($paths as $path) {
            if (! File::isDirectory($path)) {
                File::makeDirectory($path, 0755, true, true);

                // A newly created uploads tree gets its execution guard at once; an
                // existing tree is never probed here (no per-request check).
                if ($path === CmsPath::uploads()) {
                    app(\TheNguyen\CMS\Media\UploadsGuard::class)->ensureQuietly();
                }
            }
        }
    }

    private function loadRoutes(bool $installed = true): void
    {
        // AR-2 L1: a recovery-context process registers ONLY the seven recovery routes (HTTP) or
        // none (CLI): no Core web/preview/installer/upgrade/auth/account/frontend files, no
        // extension routes, no route cache.
        if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active()) {
            if (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::isHttp()) {
                \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryRoutes::register($this->app['router']);
            }

            return;
        }

        // Route cache integrity (§6.1 R3): a cached table is used only when it was built for the
        // current fingerprint; decided through `routes.cached` before Core's first loadRoutesFrom.
        if ($installed) {
            $this->decideRouteCache();
        }

        // Canonical default-locale policy: expose a generic alias so the core
        // frontend group AND active plugins can strip a duplicate default-locale
        // prefix (301 → canonical). Registered before any route file loads.
        $this->app['router']->aliasMiddleware('cms.canonical-locale', RedirectDefaultLocalePrefix::class);
        // The canonical host authority for public pages.
        $this->app['router']->aliasMiddleware('cms.canonical-host', \TheNguyen\CMS\Http\Middleware\ApplyCanonicalHost::class);
        $this->app['router']->aliasMiddleware('cms.plugin-active', \TheNguyen\CMS\Http\Middleware\EnsurePluginActive::class);

        // The ONE Core locale-apply runtime. Any route group (core
        // or plugin) attaches "cms.locale" to establish the request's public
        // locale via the active strategy — so plugins never write locale
        // bootstrap and Core stays the sole locale runtime.
        $this->app['router']->aliasMiddleware('cms.locale', \TheNguyen\CMS\Http\Middleware\ApplyPublicLocale::class);

        // P5H.1B: 301 a canonical base segment to its localized dictionary projection
        // (/vi/products/x → /vi/san-pham/x). Attached to the localized route groups.
        $this->app['router']->aliasMiddleware('cms.localized-base', \TheNguyen\CMS\Http\Middleware\RedirectToLocalizedBaseSegment::class);

        if (file_exists(self::ROUTES_WEB)) {
            $this->loadRoutesFrom(self::ROUTES_WEB);
        }

        // Secure signed preview endpoint (v1.0.0-beta.7.1.16). Registered before
        // the frontend catch-all so /cms/preview/... resolves to the
        // PreviewController rather than the generic /{slug} page resolver.
        if (file_exists(self::ROUTES_PREVIEW)) {
            $this->loadRoutesFrom(self::ROUTES_PREVIEW);
        }

        // Web Installer routes (v1.0.0-beta.6) — registered before the frontend
        // catch-all and outside the maintenance gate so /install is always
        // reachable, with its own DB-free file session.
        if (file_exists(self::ROUTES_INSTALLER)) {
            $this->loadRoutesFrom(self::ROUTES_INSTALLER);
        }

        // Manual Core Upgrade wizard — the inverse of /install:
        // registered ONLY when the site is installed, before the frontend
        // catch-all so /upgrade never resolves as a page slug, and outside the
        // maintenance gate (frontend-only) so it stays reachable during apply.
        if ($installed && file_exists(self::ROUTES_UPGRADE)) {
            $this->loadRoutesFrom(self::ROUTES_UPGRADE);
        }

        // AR-1 §3.1: recovery kit issuance in the NORMAL context only (Super Administrator, recent
        // authentication, web CSRF). Plain Core controller: the codes never sit in Livewire state.
        if ($installed) {
            $this->registerRecoveryKitRoutes();
        }

        // Frontend Authentication (v1.0.0-beta.7.1.14): middleware aliases +
        // literal auth routes registered before the frontend catch-all so
        // /login, /register, /reset-password, /email/verify win over /{slug}.
        $router = $this->app['router'];
        $router->aliasMiddleware('cms.auth', \TheNguyen\CMS\Http\Middleware\FrontendAuthenticate::class);
        $router->aliasMiddleware('cms.guest', \TheNguyen\CMS\Http\Middleware\RedirectIfFrontendAuthenticated::class);
        $router->aliasMiddleware('cms.role', \TheNguyen\CMS\Http\Middleware\RequireRole::class);
        $router->aliasMiddleware('cms.permission', \TheNguyen\CMS\Http\Middleware\RequirePermission::class);
        $router->aliasMiddleware('cms.verified', \TheNguyen\CMS\Http\Middleware\EnsureFrontendEmailVerified::class);
        $router->aliasMiddleware('cms.frontend_session', \TheNguyen\CMS\Http\Middleware\EnforceFrontendSession::class);
        // Gate 004: admin-authentication steps. `cms.admin.auth` for any plugin route that grants admin access;
        // `cms.admin.challenge` for a provider's own challenge pages.
        $router->aliasMiddleware('cms.admin.auth', \TheNguyen\CMS\Http\Middleware\RequireAdminAuthentication::class);
        $router->aliasMiddleware('cms.admin.challenge', \TheNguyen\CMS\Http\Middleware\AuthenticatedForAdminChallenge::class);
        // Filament action downloads (exports, failed import rows) live outside the panel stack.
        $this->app->booted(static function () use ($router): void {
            $router->pushMiddlewareToGroup('filament.actions', \TheNguyen\CMS\Http\Middleware\RequireAdminAuthentication::class);
        });
        $this->registerLivewirePersistentMiddleware();
        $this->registerFrontendMediaRateLimiters();
        \TheNguyen\CMS\Http\RateLimiting\FrontendAuthRateLimits::register();
        $this->registerLocalizedAuthNotificationUrls();

        if (file_exists(self::ROUTES_AUTH)) {
            $this->loadRoutesFrom(self::ROUTES_AUTH);
        }

        // Account Foundation routes (v1.0.0-beta.7.1.15) — literal /account paths
        // before the frontend catch-all, so /account never resolves as a page slug.
        if (file_exists(self::ROUTES_ACCOUNT)) {
            $this->loadRoutesFrom(self::ROUTES_ACCOUNT);
        }

        // Active plugin routes register here — after the core infra routes but
        // BEFORE the frontend catch-all, so a plugin's /{path} wins over the
        // generic /{slug} resolver. Booting active plugins reads settings (DB),
        // so it is skipped entirely before install to keep boot query-free.
        if ($installed) {
            $this->bootExtensions();
        }

        // Normally already finalized between plugin passes; this covers boots that
        // skip plugins (pre-install). Idempotent.
        $this->finalizeLocalizedRoutes();
        $this->warnOnUnsupportedRuntime();

        // Frontend routes load last so the catch-all page route is registered
        // after cms-health, reserved routes, and plugin routes.
        if (file_exists(self::ROUTES_FRONTEND)) {
            $this->loadRoutesFrom(self::ROUTES_FRONTEND);
        }
    }

    private function decideRouteCache(): void
    {
        try {
            $path = $this->app->getCachedRoutesPath();

            if (is_file($path) && ! \TheNguyen\CMS\FaultIsolation\CacheFingerprint::matches($path)) {
                $this->app->instance('routes.cached', false);
                \Illuminate\Support\Facades\Log::warning('TN CMS: the route cache was built for another extension state and is ignored; rebuild it (php artisan route:cache) or clear it.');
            }
        } catch (\Throwable) {
            $this->app->instance('routes.cached', false); // failure direction: do not use the cache
        }
    }

    /**
     * The store (Core base) plus the plugin sources Core's policy accepts.
     *
     * @return list<\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceInterface>
     */
    private static function acceptedDictionarySources(\Illuminate\Contracts\Foundation\Application $app): array
    {
        $store = new \TheNguyen\CMS\Localization\Dictionary\Composition\StoreRouteDictionarySource(
            $app->make(\TheNguyen\CMS\Localization\Dictionary\Persistence\RouteDictionaryStoreInterface::class),
        );
        $registry = $app->make(\TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionarySourceRegistry::class);

        // Composing locks the registry, so only Core's
        // finalization (or a post-boot read) may trigger it — never an early read.
        $app->make('cms.localized_routes')->assertReadable(
            ! $app instanceof \Illuminate\Foundation\Application || $app->isBooted(),
        );

        $sources = $registry->all();

        try {
            $default = $app->make('cms.language')->defaultCode();
        } catch (\Throwable) {
            $default = (string) config('app.locale', 'en');
        }

        $evaluation = (new \TheNguyen\CMS\Localization\Dictionary\Composition\PluginRouteSourcePolicy)->evaluate(
            (new \TheNguyen\CMS\Localization\Dictionary\Composition\RouteDictionaryComposer([$store]))->compose(),
            $sources,
            array_values(array_filter(explode('|', LanguageManager::routeLocalePattern()))),
            $default,
            (string) config('cms.admin_path', 'admin'),
        );

        $registry->recordEvaluation($evaluation['refused'], $evaluation['fallbacks']);

        foreach ($evaluation['refused'] as $id => $reasons) {
            \Illuminate\Support\Facades\Log::warning('TN CMS route dictionary source refused', ['source' => $id, 'reasons' => $reasons]);
        }

        return [$store, ...$evaluation['accepted']];
    }

    /**
     * Long-running workers (Octane / Swoole / RoadRunner / FrankenPHP worker mode)
     * are NOT a supported TN CMS runtime: plugin view
     * namespaces and boot-time registries are per worker. Warn once per worker so
     * operators see it; persisted-state checks (cms.plugin-active, cms_plugin_view)
     * still fail closed for a deactivated plugin.
     */
    private function warnOnUnsupportedRuntime(): void
    {
        if (\TheNguyen\CMS\Support\CmsInfo::isLongRunningWorker()) {
            \Illuminate\Support\Facades\Log::warning('TN CMS: long-running worker runtime detected; it is not a supported runtime. Restart workers after activating or deactivating plugins or switching themes.');
        }
    }

    private function finalizeLocalizedRoutes(): void
    {
        try {
            $this->app->make('cms.localized_routes')->finalize();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ClearSettingsCacheCommand::class,
                DemoListCommand::class,
                DemoImportCommand::class,
                DemoResetCommand::class,
                PluginActivateCommand::class,
                PluginDeactivateCommand::class,
                \TheNguyen\CMS\Console\Commands\PluginUninstallCommand::class,
                PluginListCommand::class,
                \TheNguyen\CMS\Console\Commands\ContentOwnerCommand::class,
                \TheNguyen\CMS\Console\Commands\ContentOwnershipReconcileCommand::class,
                \TheNguyen\CMS\Console\Commands\ContentOwnershipAdoptersCommand::class,
                SlugRebuildCommand::class,
                MenuLocalizedUrlRepairCommand::class,
                ThemePublishCommand::class,
                DiagnoseLocalizationCommand::class,
                \TheNguyen\CMS\Console\Commands\MediaPurgeDeletedFilesCommand::class,
                \TheNguyen\CMS\Console\Commands\UploadsGuardCommand::class,
                // Trusted operator identity workflows.
                \TheNguyen\CMS\Console\Commands\Security\SecurityPreflightCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\ApproveIdentitiesCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\GrantSuperAdminCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\RevokeSuperAdminCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\CreateSuperAdminCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\ChangeIdentityEmailCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\RevokeSessionsCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\SecurityEventsCommand::class,
                \TheNguyen\CMS\Console\Commands\Security\RecoverSecurityStateCommand::class,
                \TheNguyen\CMS\Console\Commands\RecoveryKitCommand::class,
                \TheNguyen\CMS\Console\Commands\ThemeFallbackCommand::class,
            ]);
        }

        // §7.5 / NOD-1: workers and the scheduler never process while a trigger file is present or in
        // a CLI recovery context (jobs and scheduled callbacks may need extension code).
        $this->app['events']->listen(\Illuminate\Console\Events\CommandStarting::class, static function (\Illuminate\Console\Events\CommandStarting $event): void {
            if (in_array((string) $event->command, ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)
                && (\TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active() || \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::triggerPresent())) {
                \Illuminate\Support\Facades\Log::warning('TN CMS: '.$event->command.' refused: recovery is active.');

                throw new \RuntimeException('TN CMS recovery is active: workers and the scheduler do not run. Remove the trigger file / leave CLI recovery, then restart workers.');
            }
        });

        // §6.1 R3 / §6.2: record the extension-state fingerprint next to a cache Core just built
        // (after the cache: fail-safe). Never in a recovery context.
        $this->app['events']->listen(\Illuminate\Console\Events\CommandFinished::class, function (\Illuminate\Console\Events\CommandFinished $event): void {
            if ($event->exitCode !== 0 || \TheNguyen\CMS\FaultIsolation\Recovery\RecoveryContext::active() || ! in_array((string) $event->command, ['route:cache', 'config:cache', 'optimize'], true)) {
                return;
            }

            try {
                \TheNguyen\CMS\FaultIsolation\CacheFingerprint::record($this->app->getCachedRoutesPath());
                \TheNguyen\CMS\FaultIsolation\CacheFingerprint::record($this->app->getCachedConfigPath());
            } catch (\Throwable) {
                // No fingerprint: the cache is ignored (routes) or reported stale (config).
            }
        });

        \TheNguyen\CMS\Security\SystemContext::trackQueuedJobs($this->app);
        \TheNguyen\CMS\Security\SystemContext::trackCommandsAndSchedule($this->app);

        // The resolved name (abbreviations included), for the process's own command and every Artisan::call(),
        // console or HTTP (the web installer and updater run migrations through Artisan::call()).
        $this->app['events']->listen(\Illuminate\Console\Events\CommandStarting::class, static function (\Illuminate\Console\Events\CommandStarting $event): void {
            self::enterCommandCoordination((string) $event->command, $event->input);
        });
        $this->app['events']->listen(\Illuminate\Console\Events\CommandFinished::class, static function (\Illuminate\Console\Events\CommandFinished $event): void {
            self::leaveCommandCoordination((string) $event->command, $event->input);
        });
    }

    /**
     * Console commands that change the database or Core-owned public files. A Core upgrade's rollback restores
     * its database snapshot and promotes those files, so none of them may overlap an upgrade.
     * Read-only commands (migrate:status, tncms:demo:list) are not listed.
     */
    public const UPGRADE_COORDINATED_COMMANDS = [
        'migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'migrate:install',
        'db:wipe', 'db:seed', 'tncms:demo:import', 'tncms:demo:reset', 'theme:publish',
    ];

    /** @var list<array{0: string, 1: bool, 2: bool}> one entry per coordinated command running in this process: [run key, holds the gate, holds the migration lock] */
    private static array $commandHolds = [];

    /**
     * A coordinated command holds the Core-upgrade gate shared for its whole run,
     * whether an operator launched it or code called Artisan::call(). It is refused while an upgrade holds its
     * reservation or an attempt needs recovery, and an upgrade cannot start while it runs. The only reuse is
     * authority this process already holds: the upgrade's own step (its OS execution lock) and a lifecycle
     * operation's gate. Paired with {@see leaveCommandCoordination()} through CommandFinished, which Symfony
     * dispatches after a success, a failure and an exception alike; a killed process loses its OS lock.
     */
    public static function enterCommandCoordination(string $command, ?object $input = null): void
    {
        if (! in_array($command, self::UPGRADE_COORDINATED_COMMANDS, true)) {
            return;
        }

        self::$commandHolds[] = [self::commandRunKey($command, $input), false, false]; // CommandFinished pops it even when this start is refused
        if (app('cms.upgrade')->lock()->executionHeldHere()) {
            return;
        }

        try {
            ExtensionInstallTransaction::enterForCommand();
        } catch (\TheNguyen\CMS\Exceptions\ExtensionInstallBusyException) {
            throw new \RuntimeException('A Core upgrade is in progress or needs recovery. Database migrations are paused (with demo imports and theme publishing) until it is completed, recovered or discarded (see /upgrade).');
        } catch (\Throwable $e) {
            // Fail closed with a clear reason (e.g. storage/app not writable), never a raw lock error.
            throw new \RuntimeException('Could not verify that no Core upgrade is in progress, so '.$command.' was not started: '.$e->getMessage(), 0, $e);
        }
        self::$commandHolds[array_key_last(self::$commandHolds)][1] = true;

        // One database maintenance operation at a time on this node.
        if (str_starts_with($command, 'migrate') || $command === 'db:wipe' || $command === 'db:seed') {
            try {
                ExtensionInstallTransaction::enterMigrationRun();
            } catch (\TheNguyen\CMS\Exceptions\ExtensionInstallBusyException $e) {
                throw new \RuntimeException($e->getMessage().' '.$command.' was not started.');
            }
            self::$commandHolds[array_key_last(self::$commandHolds)][2] = true;
        }
    }

    public static function leaveCommandCoordination(string $command, ?object $input = null): void
    {
        // Pop only this command's own entry: a finish whose start never reached this listener (an earlier
        // listener threw) must not release an outer command's hold.
        $top = self::$commandHolds === [] ? null : self::$commandHolds[array_key_last(self::$commandHolds)];
        if ($top === null || $top[0] !== self::commandRunKey($command, $input)) {
            return;
        }

        array_pop(self::$commandHolds);
        if ($top[2]) {
            ExtensionInstallTransaction::leaveMigrationRun();
        }
        if ($top[1]) {
            ExtensionInstallTransaction::leaveForCommand();
        }
    }

    /** CommandStarting and CommandFinished carry the same input instance, so a run is told apart from a same-name one. */
    private static function commandRunKey(string $command, ?object $input): string
    {
        return $input === null ? $command : $command.'#'.spl_object_id($input);
    }
}
