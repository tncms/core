<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Support\ExtensionDiscovery;
use TheNguyen\CMS\Support\Theme;
use TheNguyen\CMS\Support\ThemeOptionGroup;

/**
 * Discovers themes on disk, tracks the active theme via cms_settings
 * ("theme.active"), and publishes theme assets into the public directory
 * (copy, never symlink — shared-hosting friendly).
 */
class ThemeManager
{
    private const ACTIVE_KEY = 'theme.active';

    /** Fault Isolation §5.1: the committed theme's activation record, committed with theme.active. */
    private const RECORD_KEY = 'extensions.theme_activation_record';

    /** @var array<string, bool> per-request memo: may this theme's code run? */
    private array $runnable = [];

    /**
     * Field types a theme option schema may declare (v0.9.9). Anything else is
     * skipped with a logged warning.
     */
    public const THEME_OPTION_FIELD_TYPES = ['text', 'textarea', 'boolean', 'number', 'select', 'image', 'color', 'page'];

    /**
     * Per-request memo of a theme's functions.php return value, keyed by slug.
     * Avoids repeated disk reads and re-`require` redeclaration risk.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $configCache = [];

    /**
     * Per-request registry memo for the directory scans (valid + invalid
     * themes). The themes directory only changes on install/delete/activate,
     * so a single scan per request is enough; reset by {@see flushRegistry()}.
     *
     * @var array<int, \TheNguyen\CMS\Support\Theme>|null
     */
    private ?array $allCache = null;

    /** @var array<int, array<string, string>>|null */
    private ?array $invalidCache = null;

    /**
     * All discovered themes, keyed numerically and ordered by slug.
     *
     * @return array<int, Theme>
     */
    public function all(): array
    {
        if ($this->allCache !== null) {
            return $this->allCache;
        }

        $root = $this->themesRoot();

        if (! File::isDirectory($root)) {
            return $this->allCache = [];
        }

        $themes = [];

        foreach (File::directories($root) as $path) {
            if (ExtensionDiscovery::isIgnored(basename($path))) {
                continue;
            }

            $theme = $this->buildFromPath($path);

            if ($theme !== null) {
                $themes[$theme->slug] = $theme;
            }
        }

        ksort($themes);

        return $this->allCache = array_values($themes);
    }

    /**
     * Drop the per-request registry memo. Call after any change to the themes
     * directory (install / delete / activate) so the next scan sees fresh state.
     */
    public function flushRegistry(): void
    {
        $this->allCache = null;
        $this->invalidCache = null;
        $this->configCache = [];
        $this->runnable = [];
    }

    public function find(string $slug): ?Theme
    {
        if ($slug === '' || ExtensionDiscovery::isIgnored($slug)) {
            return null;
        }

        $path = $this->themePath($slug);

        if (! File::isDirectory($path)) {
            return null;
        }

        return $this->buildFromPath($path);
    }

    /**
     * The raw stored active-theme slug (cms_settings "theme.active"), or null
     * when the setting is unset/empty. This is the *explicit* selection, which
     * may not resolve to a theme on disk — use active() for the effective theme.
     */
    /** The committed stored active slug (never the request cache). */
    public function committedActiveSlug(): ?string
    {
        $slug = settings()->readCommitted(self::ACTIVE_KEY);

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    public function activeSlug(): ?string
    {
        $slug = settings(self::ACTIVE_KEY);

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * The effective active theme. Resolution order:
     *   1. the explicitly stored "theme.active" theme, if it exists on disk;
     *   2. otherwise the "default" theme, if present;
     *   3. otherwise the first discovered (valid) theme;
     *   4. null only when no valid theme exists at all.
     *
     * This guarantees there is always an effective active theme as long as one
     * valid theme folder exists, so the frontend never silently renders with no
     * theme just because "theme.active" was cleared. See CMS_ARCHITECTURE.md §10.
     */
    public function active(): ?Theme
    {
        $slug = $this->activeSlug();

        if ($slug !== null) {
            $theme = $this->find($slug);

            if ($theme !== null && $this->mayRun($theme)) {
                return $theme;
            }
        }

        return $this->effectiveFallback();
    }

    /**
     * The fallback theme when the committed theme is missing or may not run: the "default"
     * theme, only when it passed validation (a verified Core-owned tree or its own activation
     * record). Never "the first discovered theme" (Fault Isolation §5.4): with no validated
     * theme the frontend answers the Core 503.
     */
    private function effectiveFallback(): ?Theme
    {
        $default = $this->find('default');

        return $default !== null && $this->mayRun($default) ? $default : null;
    }

    /**
     * A theme's code and views may run only when it is a verified Core-owned tree (release
     * manifest digests, NOD-4 a) or the committed activation record names exactly this slug,
     * version and manifest (TC9). Otherwise it is "Activation required".
     */
    public function mayRun(Theme $theme): bool
    {
        return $this->runnable[$theme->slug] ??= app('cms.core_owned_extensions')->isVerifiedCoreTree('theme', $theme->slug, $theme->path)
            || self::recordNames($this->activationRecord(), $theme);
    }

    /** The theme activation record from the same settings snapshot as theme.active. */
    public function activationRecord(): ?array
    {
        $record = settings(self::RECORD_KEY);

        return is_array($record) ? $record : null;
    }

    private static function recordNames(?array $record, Theme $theme): bool
    {
        return $record !== null
            && is_string($record['slug'] ?? null) && hash_equals($record['slug'], $theme->slug)
            && \TheNguyen\CMS\FaultIsolation\ActivationRecord::matches($record, $theme->version, $theme->path.DIRECTORY_SEPARATOR.'theme.json');
    }

    /**
     * Configured theme state for the admin and diagnostics: 'active', 'missing' (committed
     * slug not discovered) or 'activation_required' (discovered but not validated).
     */
    public function committedState(): ?string
    {
        $slug = $this->activeSlug();

        if ($slug === null) {
            return null;
        }

        $theme = $this->find($slug);

        return match (true) {
            $theme === null => 'missing',
            ! $this->mayRun($theme) => 'activation_required',
            default => 'active',
        };
    }

    /**
     * Verified legacy backfill of the theme record (Fault Isolation §5.3), run only by the Core
     * migration. The committed theme (or `default` when none is set) gets a record only if its
     * manifest, required views and asset manifest validate at file level; theme PHP never runs.
     * An existing record is kept. Returns the outcome.
     */
    public function backfillActivationRecord(\TheNguyen\CMS\Security\SystemContext $context): string
    {
        // One implementation, also runnable inside the previous release's updater (P09-NEW-001).
        $outcome = (new \TheNguyen\CMS\FaultIsolation\ActivationRecordBackfill)->theme($context);
        $this->flushRegistry();

        return $outcome;
    }

    /**
     * The RA-5 / CLI fallback switch (AR-2 §3.1, NF-2): set the committed theme to the Core-owned
     * `default`, NOT an activation. Under the theme lifecycle lock and journal (`theme.activate`,
     * operation fallback_switch), inside one EXTENSION_STATE transaction: re-check the actor at use;
     * verify `default` against the release manifest UNCACHED (NF-3; mismatch or no manifest =
     * refuse); validate at file level only; write theme.active. Runs no theme PHP, compiles no
     * Blade, registers no `theme::`, runs no probe. Effective at the next normal boot, which
     * applies the gate again. Asset publication is a file copy; its failure is journaled partial.
     */
    public function fallbackToCoreDefault(LifecycleActor $actor): bool
    {
        LifecycleActor::authorize($actor, 'theme.fallback', 'default');

        return ExtensionInstallTransaction::exclusively($this->themesRoot(), ['default'], function () use ($actor): bool {
            LifecycleActor::authorize($actor, 'theme.fallback', 'default');
            $journal = app(\TheNguyen\CMS\Security\LifecycleJournal::class);
            $operationId = $journal->begin($actor, 'theme.activate', 'default');
            $stage = 'checks';

            try {
                $switched = \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, function () use ($actor, &$stage): bool {
                    $actor->atUse();
                    $this->flushRegistry();
                    $default = $this->find('default');

                    if ($default === null
                        || ! app('cms.core_owned_extensions')->isVerifiedCoreTree('theme', 'default', $default->path, fresh: true)
                        || ! $this->validatesAtFileLevel('default')) {
                        return false;
                    }

                    $stage = 'switch';
                    settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::ACTIVE_KEY, 'default', 'string', [
                        'is_public' => true,
                        'autoload' => true,
                    ]);

                    return true;
                });
            } catch (\Throwable $e) {
                $journal->finish($actor, 'theme.activate', 'default', $operationId, false, \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE, ['operation' => 'fallback_switch', 'stage' => $stage, 'error' => class_basename($e)]);

                throw $e;
            }

            if (! $switched) {
                $journal->finish($actor, 'theme.activate', 'default', $operationId, false, \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE, ['operation' => 'fallback_switch', 'stage' => 'checks']);

                return false;
            }

            $reason = null;
            try {
                if (app('cms.theme_publisher')->publishAtomic('default')->errors !== []) {
                    $reason = \TheNguyen\CMS\Security\LifecycleJournal::PARTIAL;
                }
            } catch (\Throwable) {
                $reason = \TheNguyen\CMS\Security\LifecycleJournal::PARTIAL; // the next normal boot republishes
            }

            settings()->clearCache();
            $this->flushRegistry();

            return $journal->finish($actor, 'theme.activate', 'default', $operationId, true, $reason, ['operation' => 'fallback_switch', 'stage' => 'switched']);
        });
    }

    /**
     * File-level validation (no require/include, no Blade compile): manifest parses (find()),
     * every required view file exists in the theme's own hierarchy, the asset manifest parses.
     */
    public function validatesAtFileLevel(string $slug): bool
    {
        if ($this->find($slug) === null || ! $this->requiredViewsResolvable($slug)) {
            return false;
        }

        try {
            return app('cms.theme_assets')->resolve($slug)->isValid();
        } catch (\Throwable) {
            return false;
        }
    }

    private function storeRecord(Theme $theme, string $operationId): void
    {
        settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::RECORD_KEY, ['slug' => $theme->slug] + \TheNguyen\CMS\FaultIsolation\ActivationRecord::make($theme->version, $theme->path.DIRECTORY_SEPARATOR.'theme.json', $operationId), 'array', [
            'is_public' => false,
            'autoload' => true,
            'description' => 'Theme activation record (Fault Isolation)',
        ]);
        $this->runnable = [];
    }

    /**
     * True when at least one valid theme exists and an effective active theme
     * is resolvable. Used by /cms-health (never throws upstream).
     */
    public function themeSystemReady(): bool
    {
        try {
            return $this->active() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Standalone deactivation is not offered: TN CMS always requires exactly one
     * effective active theme, and the admin only ever *switches* the active
     * theme via activate(). This therefore always returns false in the normal
     * admin context (there is no Deactivate button). See CMS_ARCHITECTURE.md §10.
     */
    public function canDeactivate(): bool
    {
        return false;
    }

    /** Maximum parent-chain depth (child + ancestors). Guards runaway/cyclic chains. */
    public const MAX_PARENT_DEPTH = 8;

    /**
     * Resolve a theme's explicit parent chain, child first (EG-6 parent/child,
     * §12/§24). A theme's parent comes ONLY from its theme.json "parent" key —
     * never inferred from directory name. The walk stops (recording an error) on
     * a self-parent, a cycle, a missing/invalid parent, or an over-deep chain, so
     * activation can fail closed rather than resolve an unsafe hierarchy.
     *
     * @return array{chain: list<string>, errors: list<string>}
     */
    public function resolveParentChain(string $slug): array
    {
        $chain = [];
        $errors = [];
        $seen = [];
        $current = $slug;

        for ($depth = 0; $depth < self::MAX_PARENT_DEPTH; $depth++) {
            if (isset($seen[$current])) {
                $errors[] = "Theme parent cycle detected at '{$current}'.";

                return ['chain' => $chain, 'errors' => $errors];
            }

            $seen[$current] = true;
            $chain[] = $current;

            $manifest = $this->manifest($current);
            $parent = is_array($manifest) ? ($manifest['parent'] ?? null) : null;

            if (! is_string($parent) || trim($parent) === '') {
                return ['chain' => $chain, 'errors' => $errors];
            }

            $parent = trim($parent);

            if ($parent === $current) {
                $errors[] = "Theme '{$current}' declares itself as its own parent.";

                return ['chain' => $chain, 'errors' => $errors];
            }

            if ($this->find($parent) === null) {
                $errors[] = "Theme '{$current}' declares missing/invalid parent '{$parent}'.";

                return ['chain' => $chain, 'errors' => $errors];
            }

            $current = $parent;
        }

        $errors[] = "Theme parent chain for '{$slug}' exceeds the maximum depth of ".self::MAX_PARENT_DEPTH.'.';

        return ['chain' => $chain, 'errors' => $errors];
    }

    /**
     * Slugs of active themes whose declared parent chain includes $slug — i.e.
     * child themes that would be invalidated if $slug were deleted/uninstalled
     * (EG-6 active-child parent lifecycle protection, §24). Only the effective
     * ACTIVE theme is considered, since that is the hierarchy currently rendering.
     *
     * @return list<string>
     */
    public function activeDependentsOf(string $slug): array
    {
        try {
            $activeSlug = $this->active()?->slug;
        } catch (\Throwable) {
            return [];
        }

        if ($activeSlug === null || $activeSlug === $slug) {
            return [];
        }

        $chain = $this->resolveParentChain($activeSlug)['chain'];

        // The active theme depends on $slug only as an ANCESTOR (not itself).
        return in_array($slug, array_slice($chain, 1), true) ? [$activeSlug] : [];
    }

    /**
     * Core views a theme must be able to render (resolved through the theme's
     * own view hierarchy: child then declared parents; never the default theme).
     */
    private const REQUIRED_VIEWS = [
        'layouts/master',
        'pages/page',
        'posts/post',
        'archives/index',
    ];

    /** Journal: the reason recorded for the last activation (nested in deactivate). */
    private ?string $lastActivationReason = null;

    /**
     * Activate (switch to) a theme by slug — transactional and safe.
     *
     * Steps, in order; on any failure the previously active theme is left
     * unchanged and the method returns false (the caller surfaces an error and
     * the frontend keeps using the old theme):
     *   1. remember the current active slug;
     *   2. validate the target manifest (find() returns null when invalid);
     *   3. verify the target theme provides the required views (EG-6: target only, no Default fallback);
     *   4. publish the target theme's assets;
     *   5. set theme.active = target slug;
     *   6. clear the settings cache and re-register the view namespace.
     *
     * Nothing is mutated until step 5, so steps 2–4 act as a pre-flight that
     * cannot corrupt the live active theme.
     */
    public function activate(string $slug, ?LifecycleActor $actor = null): bool
    {
        LifecycleActor::authorize($actor, 'theme.activate', $slug);

        // The theme and its parent chain are locked
        // (sorted) against a concurrent delete, install or update of any of them, before the
        // journal records `started`.
        $locked = [$slug, ...$this->resolveParentChain($slug)['chain']];

        try {
            return ExtensionInstallTransaction::exclusively(
                $this->themesRoot(),
                $locked,
                fn (): bool => $this->activateLocked($slug, $actor, $locked),
            );
        } catch (\TheNguyen\CMS\Exceptions\ExtensionInstallBusyException) {
            $this->lastActivationReason = \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE;
            app(\TheNguyen\CMS\Security\LifecycleJournal::class)->recordBusy($actor, 'theme.activate', $slug);

            return false;
        }
    }

    /** @param  list<string>  $locked  the slugs whose operation locks this process holds */
    private function activateLocked(string $slug, LifecycleActor $actor, array $locked): bool
    {
        // Review R1-J3: the parent chain resolved before locking may have changed (a concurrent
        // update of the theme). Refuse as busy unless every theme in the current chain is locked.
        if (array_diff([$slug, ...$this->resolveParentChain($slug)['chain']], $locked) !== []) {
            throw new \TheNguyen\CMS\Exceptions\ExtensionInstallBusyException('The theme changed while it was being activated. Try again.');
        }

        // A theme's functions.php is executable code.
        LifecycleActor::authorize($actor, 'theme.activate', $slug);

        // Journaled. Asset publication is a
        // filesystem change the settings write cannot roll back, so a failure after
        // it is recorded as partial, never as "nothing changed".
        $journal = app(\TheNguyen\CMS\Security\LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, 'theme.activate', $slug);
        } catch (\TheNguyen\CMS\Security\AuditPersistenceException) {
            return false;
        }

        $stage = 'checks';
        $published = [];

        try {
            $ok = $this->performActivate($slug, $stage, $published, $operationId);
        } catch (\Throwable $e) {
            // Never leave a started operation without an outcome (D review).
            $this->lastActivationReason = $published === [] ? \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE : \TheNguyen\CMS\Security\LifecycleJournal::PARTIAL;
            $journal->finish($actor, 'theme.activate', $slug, $operationId, false, $this->lastActivationReason, ['stage' => $stage, 'published' => $published, 'error' => class_basename($e)]);

            throw $e;
        }
        $reason = match (true) {
            $ok => null,
            $published === [] => \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE,
            default => \TheNguyen\CMS\Security\LifecycleJournal::PARTIAL,
        };
        $this->lastActivationReason = $reason;

        return $journal->finish($actor, 'theme.activate', $slug, $operationId, $ok, $reason, ['stage' => $stage, 'published' => $published]) && $ok;
    }

    /**
     * @param  string  $stage  progress marker for the lifecycle journal
     * @param  list<string>  $published  theme slugs whose public assets were replaced
     */
    private function performActivate(string $slug, string &$stage, array &$published, string $operationId): bool
    {
        // 1. Remember the current active theme (for clarity / safety).
        $previousSlug = $this->activeSlug();

        // 2. Validate the target theme manifest.
        if ($this->find($slug) === null) {
            return false;
        }

        // 3. Verify the theme can safely render the required views.
        if (! $this->requiredViewsResolvable($slug)) {
            return false;
        }

        // 3b. Validate the declarative asset manifest (EG-6, §16/§22): a bad
        //     schema, unsafe path, missing dependency, cycle or duplicate handle
        //     fails closed here — before any publication or pointer mutation.
        try {
            if (! app('cms.theme_assets')->resolve($slug)->isValid()) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        // 3c. Validate the declarative page-template registry:
        //     an invalid id, unsafe view identifier, duplicate declaration or a
        //     view missing from the theme's own hierarchy fails closed here —
        //     a theme never activates with a broken template allowlist.
        try {
            if (app('cms.page_templates')->errorsFor($slug) !== []) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        // 3d. Probe (Fault Isolation §4, C6): the target's functions.php loads in this
        //     activating process before theme.active changes. A Throwable taints the
        //     process and propagates (journaled by activateLocked).
        $stage = 'probe';
        $this->themeConfig($slug);
        $stage = 'checks';

        // 4. Atomically publish the target theme's assets AND every declared
        //    parent's assets — each under public/themes/{owner} — so a child's
        //    owner-aware URLs to inherited parent files resolve. Staged +
        //    verified; on failure the previous live assets are restored, never
        //    partially replaced (no mixed asset authority).
        $stage = 'publish';

        try {
            $publisher = app('cms.theme_publisher');

            foreach ($this->resolveParentChain($slug)['chain'] as $chainSlug) {
                if ($publisher->publishAtomic($chainSlug)->errors !== []) {
                    return false;
                }

                $published[] = $chainSlug;
            }
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        // 5. Commit the switch. If persisting the setting fails, the previous
        //    active theme remains in place.
        $stage = 'switch';

        try {
            // theme.active and its activation record commit in ONE extension-state transaction.
            \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, function () use ($slug, $operationId): void {
                settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::ACTIVE_KEY, $slug, 'string', [
                    'is_public' => true,
                    'autoload' => true,
                ]);
                $this->storeRecord($this->find($slug), $operationId);
            });
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        $stage = 'done';

        // 6. Clear caches and re-register views so the switch takes effect.
        try {
            settings()->clearCache();
            $this->flushRegistry();
            $this->registerViews();
        } catch (\Throwable) {
            // The switch already succeeded; cache refresh is best-effort and
            // self-heals on the next request boot.
        }

        unset($previousSlug);

        return true;
    }

    /**
     * Switch the active theme to another valid theme (programmatic/internal).
     *
     * TN CMS always requires one active theme, so this never clears
     * theme.active: it switches to the first other valid theme and returns true,
     * or returns false when there is no other valid theme. The admin UI does not
     * expose a Deactivate action (see canDeactivate()); this is kept for
     * programmatic callers only. See CMS_ARCHITECTURE.md §10.
     */
    public function deactivate(?LifecycleActor $actor = null): bool
    {
        $currentSlug = $this->active()?->slug;
        LifecycleActor::authorize($actor, 'theme.deactivate', (string) $currentSlug);

        $next = null;

        foreach ($this->all() as $theme) {
            if ($theme->slug !== $currentSlug) {
                $next = $theme->slug;

                break;
            }
        }

        // The current theme and the fallback (with its
        // parent chain) are locked before the journal records `started`.
        $locked = array_values(array_filter([(string) $currentSlug, ...($next === null ? [] : [$next, ...$this->resolveParentChain($next)['chain']])], 'strlen'));

        try {
            return ExtensionInstallTransaction::exclusively($this->themesRoot(), $locked, fn (): bool => $this->deactivateLocked($actor, (string) $currentSlug, $next, $locked));
        } catch (\TheNguyen\CMS\Exceptions\ExtensionInstallBusyException) {
            $this->lastActivationReason = \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE;
            app(\TheNguyen\CMS\Security\LifecycleJournal::class)->recordBusy($actor, 'theme.deactivate', (string) $currentSlug);

            return false;
        }
    }

    /** @param  list<string>  $locked */
    private function deactivateLocked(LifecycleActor $actor, string $currentSlug, ?string $next, array $locked): bool
    {
        // Re-authorized at the final boundary, under the lock.
        \TheNguyen\CMS\Security\LifecycleActor::authorize($actor, 'theme.deactivate', $currentSlug);

        // Journaled; the nested activation has its own rows.
        $journal = app(\TheNguyen\CMS\Security\LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, 'theme.deactivate', (string) $currentSlug);
        } catch (\TheNguyen\CMS\Security\AuditPersistenceException) {
            return false;
        }

        $ok = false;
        $this->lastActivationReason = \TheNguyen\CMS\Security\LifecycleJournal::NO_CHANGE;

        try {
            if ($next !== null) {
                $ok = $this->activateLocked($next, $actor, $locked);
            }
        } catch (\Throwable $e) {
            $journal->finish($actor, 'theme.deactivate', (string) $currentSlug, $operationId, false, $this->lastActivationReason ?? \TheNguyen\CMS\Security\LifecycleJournal::PARTIAL, ['switched_to' => $next, 'error' => class_basename($e)]);

            throw $e;
        }

        // No other valid theme to fall back to — refuse (never sets null). A failed
        // fallback activation carries its own truthful reason (its own rows too).
        return $journal->finish($actor, 'theme.deactivate', (string) $currentSlug, $operationId, $ok, $ok ? null : $this->lastActivationReason, ['switched_to' => $next]) && $ok;
    }

    /**
     * True when every required view exists in the TARGET theme's own views
     * directory (EG-6: standalone-theme authority — no Default-theme fallback).
     * This mirrors how registerViews() resolves the "theme::" namespace to the
     * single active-theme authority, so a theme that passes here can render its
     * own required views. Activation fails closed when this returns false.
     * Checks files on disk because the target theme is not the active namespace yet.
     */
    public function requiredViewsResolvable(string $slug): bool
    {
        $chain = $this->resolveParentChain($slug)['chain'];

        foreach (self::REQUIRED_VIEWS as $view) {
            $relative = str_replace('/', DIRECTORY_SEPARATOR, $view).'.blade.php';

            // EG-6: standalone/child-theme authority. A required view MUST exist
            // in the theme's OWN hierarchy — the theme itself or (for a child) a
            // declared parent — never the default theme. Activation fails closed
            // (previous theme preserved) when no theme in the chain provides it.
            $found = false;

            foreach ($chain as $chainSlug) {
                if (File::exists($this->themePath($chainSlug).DIRECTORY_SEPARATOR.'views'.DIRECTORY_SEPARATOR.$relative)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Register the "theme::" Blade namespace WITHOUT touching the database.
     *
     * Resolving the active theme requires a settings (DB) read; that is not
     * available on the pre-install boot hot path or in the test harness before
     * migrations run. This variant registers the namespace purely from the
     * filesystem to a SINGLE authority (EG-6) — the explicit theme slug when its
     * views directory exists, otherwise the default theme (a whole-authority
     * fallback, never a per-view mix) — via replaceNamespace so "theme::" has
     * exactly one deterministic hint. The installed boot path then calls
     * {@see registerViews()} to switch that authority to the DB-resolved active theme.
     *
     * Safe to call during boot — performs zero queries and never throws.
     */
    public function registerViewNamespace(?string $themeSlug = null): void
    {
        try {
            $paths = $this->themeViewPaths(
                is_string($themeSlug) && $themeSlug !== '' ? $themeSlug : null
            );

            if ($paths !== []) {
                View::replaceNamespace('theme', $paths);
            }
        } catch (\Throwable) {
            // Never break application boot over theme view registration.
        }

        $this->refreshPluginViews();
    }

    /**
     * Register the "theme::" Blade namespace for the ACTIVE theme as the single
     * presentation authority (EG-6). Safe to call during boot — never throws.
     *
     * Uses View::replaceNamespace so the active theme is the ONLY hint: an
     * activated theme renders its own views and never an individual Default-theme
     * Blade under another theme's slug. When the active theme's views directory is
     * absent, {@see viewNamespacePaths()} rolls the whole authority back to the
     * default theme (never a per-view mix). Core is the sole "theme" namespace
     * owner (verified), so replaceNamespace erases no legitimate third-party hint.
     */
    public function registerViews(): void
    {
        try {
            $paths = $this->viewNamespacePaths();

            if ($paths !== []) {
                View::replaceNamespace('theme', $paths);
            }
        } catch (\Throwable) {
            // Never break application boot over theme view registration.
        }

        $this->refreshPluginViews();
    }

    /**
     * Plugin view overrides follow the theme authority:
     * whenever "theme::" changes, every active plugin namespace is recomputed.
     */
    private function refreshPluginViews(): void
    {
        try {
            if (app()->bound('cms.plugin_views')) {
                app('cms.plugin_views')->refresh();
            }
        } catch (\Throwable) {
            // Best-effort, like theme view registration itself.
        }
    }

    /**
     * Existing "views" directories for the active theme (then default).
     *
     * @return array<int, string>
     */
    public function viewNamespacePaths(): array
    {
        $activeSlug = null;

        try {
            $activeSlug = $this->active()?->slug;
        } catch (\Throwable) {
            $activeSlug = null;
        }

        return $this->themeViewPaths($activeSlug);
    }

    /**
     * The ordered "theme::" view hints for a theme (EG-6 standalone + child).
     *
     * For a standalone theme this is just its own views directory; for a child
     * it is [child/views, parent/views, …] following the declared parent chain,
     * so a child view overrides the parent and the parent supplies what the child
     * omits — a single coherent hierarchy, never a per-view Default mix. The
     * default theme is used ONLY as a whole-authority fallback when the chain
     * yields no views directory at all (e.g. pre-install boot with no slug).
     *
     * @return array<int, string>
     */
    private function themeViewPaths(?string $slug): array
    {
        $paths = [];

        if (is_string($slug) && $slug !== '') {
            foreach ($this->resolveParentChain($slug)['chain'] as $chainSlug) {
                $dir = $this->themePath($chainSlug).DIRECTORY_SEPARATOR.'views';

                if (File::isDirectory($dir)) {
                    $paths[] = $dir;
                }
            }
        }

        if ($paths !== []) {
            return $paths;
        }

        // Whole-authority fallback to the default theme (never a per-view mix).
        $defaultDir = $this->themePath('default').DIRECTORY_SEPARATOR.'views';

        return File::isDirectory($defaultDir) ? [$defaultDir] : [];
    }

    // ---------------------------------------------------------------------
    // Theme Options (v0.9.9) — functions.php loading + option schema
    // ---------------------------------------------------------------------

    /**
     * Safely load a theme's functions.php and return its array.
     *
     * functions.php is treated as a *config-returning* file: it must `return`
     * an array. A missing file returns []; a file that does not return an array,
     * or that throws, is caught/logged and returns [] — it must never crash the
     * admin or frontend. The result is memoised per slug for the request.
     *
     * @return array<string, mixed>
     */
    public function themeConfig(?string $slug = null): array
    {
        $slug = $this->resolveSlug($slug);

        if ($slug === null) {
            return [];
        }

        if (isset($this->configCache[$slug])) {
            return $this->configCache[$slug];
        }

        $file = $this->themePath($slug) . DIRECTORY_SEPARATOR . 'functions.php';

        if (! File::exists($file)) {
            return $this->configCache[$slug] = [];
        }

        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('theme:'.$slug, 'functions');

        try {
            // Include in an isolated scope so the file cannot touch $this/locals.
            $data = (static fn (): mixed => require $file)();
        } catch (\Throwable $e) {
            // Theme code failed (Fault Isolation §3.2, C6): taint, never catch-and-continue.
            throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('theme:'.$slug, 'functions', $e);
        } finally {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
        }

        return $this->configCache[$slug] = is_array($data) ? $data : [];
    }

    /**
     * The validated, normalised theme option schema for a theme.
     *
     * Reads functions.php → `options.sections`, validates each section/field,
     * and returns `['sections' => [...]]` (empty when the theme declares none or
     * the declaration is invalid). Invalid sections/fields and unsupported field
     * types are skipped (logged); duplicate field keys keep the first definition.
     *
     * @return array{sections: array<int, array<string, mixed>>}
     */
    public function themeOptionsSchema(?string $slug = null): array
    {
        $slug = $this->resolveSlug($slug);

        if ($slug === null) {
            return ['sections' => []];
        }

        // The declarative theme.options.json is authoritative (theme-architecture
        // 07/14); fall back to functions.php `options` for themes that still inline
        // their schema there.
        $options = $this->readThemeOptionsJson($slug);

        // Only the theme that may run executes its functions.php here (T26): the Themes page lists
        // inactive themes, whose PHP must stay inert; they expose options via theme.options.json only.
        if (! is_array($options) && $slug === $this->active()?->slug) {
            $config = $this->themeConfig($slug);
            $options = is_array($config['options'] ?? null) ? $config['options'] : null;
        }

        if (! is_array($options)) {
            return ['sections' => []];
        }

        return ['sections' => $this->normalizeSections($options['sections'] ?? null)];
    }

    /**
     * Read a theme's declarative options schema from theme.options.json, or null
     * when the file is missing/invalid or declares no `options` object.
     *
     * @return array<string, mixed>|null
     */
    private function readThemeOptionsJson(string $slug): ?array
    {
        $file = $this->themePath($slug) . DIRECTORY_SEPARATOR . 'theme.options.json';

        if (! File::exists($file)) {
            return null;
        }

        $data = json_decode((string) File::get($file), true);

        return is_array($data['options'] ?? null) ? $data['options'] : null;
    }

    /**
     * True when the theme declares at least one valid option section with fields.
     */
    public function hasThemeOptions(?string $slug = null): bool
    {
        return $this->themeOptionsSchema($slug)['sections'] !== [];
    }

    /**
     * Resolve a slug argument to a concrete theme slug, defaulting to the
     * effective active theme. Returns null when no theme can be resolved.
     */
    private function resolveSlug(?string $slug): ?string
    {
        if (is_string($slug) && $slug !== '') {
            return $slug;
        }

        try {
            return $this->active()?->slug;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Validate + normalise the declared sections. Field keys are deduplicated
     * globally across the whole schema (first definition wins).
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSections(mixed $sections): array
    {
        if (! is_array($sections)) {
            return [];
        }

        $result = [];
        $seenFieldKeys = [];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $key = $section['key'] ?? null;
            $label = $section['label'] ?? null;
            $fields = $section['fields'] ?? null;

            if (! $this->isSlugLike($key) || ! is_string($label) || $label === '' || ! is_array($fields)) {
                continue;
            }

            $normalizedFields = [];

            foreach ($fields as $field) {
                $normalized = $this->normalizeField($field, $seenFieldKeys);

                if ($normalized !== null) {
                    $seenFieldKeys[$normalized['key']] = true;
                    $normalizedFields[] = $normalized;
                }
            }

            if ($normalizedFields === []) {
                continue;
            }

            $result[] = [
                'key' => $key,
                'label' => $label,
                'description' => is_string($section['description'] ?? null) ? $section['description'] : '',
                // The admin tab this section belongs to.
                // Core owns the tab identity; an absent/unknown group falls back
                // to "general". Additive — never affects stored keys or values.
                'group' => ThemeOptionGroup::normalize($section['group'] ?? null),
                'fields' => $normalizedFields,
            ];
        }

        return $result;
    }

    /**
     * Validate + normalise a single field definition, or null when invalid.
     *
     * @param  array<string, true>  $seenFieldKeys
     * @return array<string, mixed>|null
     */
    private function normalizeField(mixed $field, array $seenFieldKeys): ?array
    {
        if (! is_array($field)) {
            return null;
        }

        $key = $field['key'] ?? null;
        $label = $field['label'] ?? null;
        $type = $field['type'] ?? null;

        if (! $this->isSlugLike($key) || ! is_string($label) || $label === '') {
            return null;
        }

        if (! is_string($type) || ! in_array($type, self::THEME_OPTION_FIELD_TYPES, true)) {
            Log::warning('TN CMS: unsupported theme option field type "'
                . (is_string($type) ? $type : gettype($type)) . '" for field "' . $key . '" — skipped.');

            return null;
        }

        if (isset($seenFieldKeys[$key])) {
            Log::warning('TN CMS: duplicate theme option field key "' . $key . '" — ignored (first definition wins).');

            return null;
        }

        $normalized = [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'default' => $field['default'] ?? null,
            'helper' => is_string($field['helper'] ?? null) ? $field['helper'] : null,
            'placeholder' => is_string($field['placeholder'] ?? null) ? $field['placeholder'] : null,
        ];

        if ($type === 'select') {
            $normalized['options'] = is_array($field['options'] ?? null) ? $field['options'] : [];
        }

        if ($type === 'number') {
            $normalized['min'] = is_numeric($field['min'] ?? null) ? $field['min'] : null;
            $normalized['max'] = is_numeric($field['max'] ?? null) ? $field['max'] : null;
        }

        return $normalized;
    }

    private function isSlugLike(mixed $value): bool
    {
        return is_string($value) && $value !== '' && preg_match('/^[a-z0-9_-]+$/i', $value) === 1;
    }

    /**
     * Absolute path to a theme's source directory.
     */
    public function themePath(string $slug): string
    {
        return $this->themesRoot() . DIRECTORY_SEPARATOR . $slug;
    }

    /**
     * Absolute path to a theme's source assets directory.
     */
    public function themeAssetsPath(string $slug): string
    {
        return $this->themePath($slug) . DIRECTORY_SEPARATOR . 'assets';
    }

    /**
     * Copy themes/{slug}/assets into public/themes/{slug}. Creates the
     * destination if needed; does nothing harmful when there are no assets.
     */
    public function publishAssets(string $slug): void
    {
        $destination = $this->publicThemePath($slug);

        if (! File::isDirectory($destination)) {
            File::makeDirectory($destination, 0755, true, true);
        }

        $source = $this->themeAssetsPath($slug);

        if (File::isDirectory($source)) {
            File::copyDirectory($source, $destination);
        }
    }

    private function publicThemePath(string $slug): string
    {
        $base = (string) config('cms.paths.theme_assets', public_path('themes'));

        return $base . DIRECTORY_SEPARATOR . $slug;
    }

    private function themesRoot(): string
    {
        return (string) config('cms.paths.themes', base_path('themes'));
    }

    /**
     * Required theme.json keys (must be present and non-empty strings).
     */
    private const REQUIRED_MANIFEST_KEYS = ['name', 'slug', 'version', 'author'];

    /**
     * Discover directories whose theme.json is missing or fails validation, so
     * the admin can surface them without breaking the page. Valid themes are
     * returned by all(); invalid ones only appear here.
     *
     * @return array<int, array{slug: string, reason: string}>
     */
    public function invalidThemes(): array
    {
        if ($this->invalidCache !== null) {
            return $this->invalidCache;
        }

        $root = $this->themesRoot();

        if (! File::isDirectory($root)) {
            return $this->invalidCache = [];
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
                    'reason' => 'Missing required field(s): ' . implode(', ', $missing),
                ];
            }
        }

        return $this->invalidCache = $invalid;
    }

    private function buildFromPath(string $path): ?Theme
    {
        $data = $this->readManifest($path);

        if ($data === null || $this->manifestErrors($data) !== []) {
            return null;
        }

        $screenshotFile = $path . DIRECTORY_SEPARATOR . 'screenshot.png';
        $screenshot = File::exists($screenshotFile) ? $screenshotFile : null;

        return new Theme(
            name: (string) $data['name'],
            slug: (string) $data['slug'],
            version: (string) $data['version'],
            author: (string) $data['author'],
            description: $this->stringOrNull($data['description'] ?? null) ?? '',
            path: $path,
            screenshot: $screenshot,
            supports: is_array($data['supports'] ?? null) ? $data['supports'] : [],
            authorUri: $this->stringOrNull($data['author_uri'] ?? null),
            supportEmail: $this->stringOrNull($data['support_email'] ?? null),
        );
    }

    /**
     * The raw decoded theme.json for a slug, or null when missing/invalid.
     * Used by the declarative asset-manifest resolver and parent/child
     * resolution (EG-6, v1.0.0-beta.7.1.24) — the manifest is the authoritative
     * declaration of a theme's assets and explicit parent.
     *
     * @return array<string, mixed>|null
     */
    public function manifest(string $slug): ?array
    {
        if ($slug === '' || ExtensionDiscovery::isIgnored($slug)) {
            return null;
        }

        $path = $this->themePath($slug);

        if (! File::isDirectory($path)) {
            return null;
        }

        return $this->readManifest($path);
    }

    /**
     * Why readManifest() returned null for an extension folder, naming the JSON parser error so the
     * invalid-extension list tells the author what to fix. Only called for folders already known to be invalid.
     */
    private function unreadableManifestReason(string $path): string
    {
        $jsonFile = $path . DIRECTORY_SEPARATOR . 'theme.json';

        if (! File::exists($jsonFile)) {
            return 'Missing theme.json';
        }

        $data = json_decode((string) File::get($jsonFile), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return 'Invalid theme.json: ' . json_last_error_msg();
        }

        return is_array($data) ? 'Invalid theme.json' : 'Invalid theme.json: the top level must be a JSON object';
    }

    /**
     * Read and JSON-decode a theme's theme.json, or null when missing/invalid.
     *
     * @return array<string, mixed>|null
     */
    private function readManifest(string $path): ?array
    {
        $jsonFile = $path . DIRECTORY_SEPARATOR . 'theme.json';

        if (! File::exists($jsonFile)) {
            return null;
        }

        $data = json_decode((string) File::get($jsonFile), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Required manifest keys that are missing or empty.
     *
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

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
