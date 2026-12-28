<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Str;
use TheNguyen\CMS\Contracts\PluginUninstaller;
use TheNguyen\CMS\Exceptions\ExtensionInstallBusyException;
use TheNguyen\CMS\Security\AuditPersistenceException;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\LifecycleJournal;
use TheNguyen\CMS\Support\Plugin;
use TheNguyen\CMS\Support\PluginActivationResult;
use TheNguyen\CMS\Support\PluginIdentity;
use TheNguyen\CMS\Support\PluginUninstallResult;

/**
 * The plugin lifecycle orchestrator.
 *
 * Activation is more than flipping a flag: a plugin's database must be installed
 * BEFORE it is marked active, or its dashboard 500s on the first request with a
 * missing-table error. This manager enforces the full flow:
 *
 *   validate → requirements → beforeActivate → migrate → seed → verify → mark active → afterActivate
 *
 * Failure policy (never leave a plugin half-installed): if migrations/seeders
 * fail or verification does not pass, the plugin is NOT marked active, the error
 * is recorded for the UI, and a friendly {@see PluginActivationResult} is
 * returned. Activation is idempotent — an already-active plugin is a no-op, and
 * already-applied migrations are never rerun.
 *
 * Deactivation only disables the plugin; it NEVER rolls back migrations (a
 * plugin's data must survive a disable/enable cycle).
 *
 * Dependencies: activation refuses
 * unmet `requires` BEFORE anything runs; deactivation and uninstall refuse
 * while an active plugin requires the target. The PluginDependencyResolver is
 * the single evaluator.
 *
 * Uninstall: see {@see uninstall()}.
 *
 * Lifecycle hooks fire a generic `cms.plugin.*` action: before/after activate,
 * deactivate and uninstall. The upgrade seams exist but Core does not call them.
 */
class PluginLifecycleManager
{
    public function __construct(
        private readonly ExtensionManager $extensions,
        private readonly PluginDatabaseManager $database,
        private readonly PluginInstallationGuard $guard,
        private readonly ?PluginDependencyResolver $dependencies = null,
    ) {}

    private function dependencies(): PluginDependencyResolver
    {
        return $this->dependencies ?? app('cms.plugin_dependencies');
    }

    /**
     * Activate a plugin, installing its database first. Idempotent and tolerant:
     * it always returns a result rather than throwing.
     *
     * The plugin's operation lock (shared with install,
     * update and delete) is taken before the journal records `started` and held until the
     * outcome is recorded, so a `started` row without an outcome seen under the lock can only
     * belong to an interrupted operation.
     */
    public function activate(string $slug, ?LifecycleActor $actor = null): PluginActivationResult
    {
        LifecycleActor::authorize($actor, 'plugin.activate', $slug);

        try {
            return $this->exclusively($slug, fn (): PluginActivationResult => $this->activateLocked($slug, $actor), runsCode: true);
        } catch (ExtensionInstallBusyException $e) {
            app(LifecycleJournal::class)->recordBusy($actor, 'plugin.activate', $slug);

            return PluginActivationResult::failed($slug, $e->getMessage());
        }
    }

    private function activateLocked(string $slug, LifecycleActor $actor): PluginActivationResult
    {
        // Super Administrator or trusted command only.
        LifecycleActor::authorize($actor, 'plugin.activate', $slug);

        // Journaled; `started` is committed before any change.
        $journal = app(LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, 'plugin.activate', $slug);
        } catch (AuditPersistenceException) {
            return PluginActivationResult::failed($slug, 'The security audit is unavailable; nothing was changed.');
        }

        $stage = 'checks';

        try {
            $result = $this->performActivate($slug, $actor, $stage, $operationId);
        } catch (\Throwable $e) {
            $journal->finish($actor, 'plugin.activate', $slug, $operationId, false, self::changesNothing($stage) ? LifecycleJournal::NO_CHANGE : LifecycleJournal::PARTIAL, ['stage' => $stage, 'error' => class_basename($e)]);

            throw $e;
        }

        $reason = match (true) {
            $result->alreadyActive => LifecycleJournal::NO_CHANGE,
            $result->success => null,
            self::changesNothing($stage) => LifecycleJournal::NO_CHANGE,
            default => LifecycleJournal::PARTIAL,
        };
        $details = ['stage' => $stage, 'migrations' => count($result->ranMigrations)];

        if (! $journal->finish($actor, 'plugin.activate', $slug, $operationId, $result->success, $reason, $details) && $result->success) {
            return PluginActivationResult::failed($slug, 'The plugin was activated, but the security audit could not record it; review the plugin state.', $result->ranMigrations);
        }

        return $result;
    }

    /** A failure at these stages ran no plugin install step: nothing changed. */
    private static function changesNothing(string $stage): bool
    {
        return in_array($stage, ['checks', 'before_activate'], true);
    }

    /**
     * @param  string  $stage  progress marker for the lifecycle journal
     */
    private function performActivate(string $slug, LifecycleActor $actor, string &$stage, string $operationId): PluginActivationResult
    {
        $plugin = $this->extensions->findPlugin($slug);

        if ($plugin === null) {
            return PluginActivationResult::invalid($slug, 'The plugin is missing or has an invalid manifest.');
        }

        // Decided on the committed state, under the plugin's operation lock. Configured active with a
        // record that does not match the discovered version/manifest (reinstall, file copy, interrupted
        // update: "Activation required") is NOT already active: the full activation runs again.
        if ($this->extensions->isPluginActiveAndRecordedCommitted($slug)) {
            return PluginActivationResult::alreadyActive($slug);
        }

        // Every declared provider must resolve to a file before any plugin code runs (Fault Isolation §3.1).
        foreach ($plugin->providers as $provider) {
            if (! $this->extensions->providerFileResolves($plugin, $provider)) {
                return PluginActivationResult::invalid($slug, 'A declared service provider of the plugin does not resolve to a file under its src/ directory.');
            }
        }

        // A shared PHP namespace refuses before any of this plugin's code is loaded.
        $conflict = $this->phpNamespaceConflict($plugin);

        if ($conflict !== null) {
            return PluginActivationResult::invalid($slug, $conflict);
        }

        // Unmet requirements refuse before any hook, migration or state change.
        $requirements = $this->dependencies()->check($plugin);

        if (! $requirements->ok()) {
            return PluginActivationResult::unmetRequirements($slug, $requirements->message());
        }

        // Make the plugin's own classes (migrations, seeders, providers) loadable
        // this request, even though it was inactive when the request booted.
        $this->extensions->ensurePluginAutoload($plugin);

        $stage = 'before_activate';
        $this->beforeActivate($plugin);

        $stage = 'install';
        $install = $this->database->install($plugin);

        if (! $install->ok) {
            // Never leave the plugin half-installed: it stays INACTIVE, and the
            // error is recorded so the UI can offer "View Error" / "Run Installation".
            $this->guard->recordError($slug, $install->error);

            return PluginActivationResult::failed($slug, $install->error, $install->ranMigrations);
        }

        $this->guard->clearError($slug);

        // Probe D: the plugin's providers register and boot in this process before it is marked
        // active. A Throwable taints the process and is journaled `partial` stage `boot_probe`; a
        // fatal leaves `started` without outcome (Recovery required).
        $stage = 'boot_probe';
        $conflict = $this->extensions->probePlugin($plugin);

        if ($conflict !== null) {
            // Its database is installed (kept, as after any failed activation); it is NOT marked active.
            return PluginActivationResult::failed($slug, $conflict, $install->ranMigrations);
        }

        $stage = 'activate';

        // The registry primitive, never the public facade (which delegates here); it re-checks the actor
        // and writes the activation record in the same transaction as the active set.
        if (! $this->extensions->markPluginActive($slug, $actor, $operationId)) {
            return PluginActivationResult::failed($slug, 'The plugin database installed but the plugin could not be marked active.', $install->ranMigrations);
        }

        $this->markPermissionSyncPending($slug);
        $stage = 'lifecycle_hook';
        $this->afterActivate($plugin);

        return PluginActivationResult::activated($slug, $install);
    }

    /**
     * Deactivate a plugin. Disables it only — migrations are intentionally left
     * in place (no rollback). Idempotent. Refused (false, no hook fires) while
     * an active plugin requires it; {@see deactivationBlockers()} names them.
     */
    public function deactivate(string $slug, ?LifecycleActor $actor = null): bool
    {
        LifecycleActor::authorize($actor, 'plugin.deactivate', $slug);

        try {
            return $this->exclusively($slug, fn (): bool => $this->deactivateLocked($slug, $actor));
        } catch (ExtensionInstallBusyException) {
            app(LifecycleJournal::class)->recordBusy($actor, 'plugin.deactivate', $slug);

            return false;
        }
    }

    private function deactivateLocked(string $slug, LifecycleActor $actor): bool
    {
        // Super Administrator or trusted command only.
        LifecycleActor::authorize($actor, 'plugin.deactivate', $slug);

        // Journaled.
        $journal = app(LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, 'plugin.deactivate', $slug);
        } catch (AuditPersistenceException) {
            return false;
        }

        // Refused (no hook fires) while an active plugin requires it.
        // Decided under the plugin's operation lock and journaled as no change.
        $blockers = $this->deactivationBlockers($slug);
        if ($blockers !== []) {
            $journal->finish($actor, 'plugin.deactivate', $slug, $operationId, false, LifecycleJournal::NO_CHANGE, ['blocked_by' => count($blockers)]);

            return false;
        }

        try {
            $plugin = $this->extensions->findPlugin($slug);

            if ($plugin !== null) {
                $this->beforeDeactivate($plugin);
            }

            $ok = $this->extensions->markPluginInactive($slug, $actor); // the registry primitive

            if ($ok && $plugin !== null) {
                $this->afterDeactivate($plugin);
            }
        } catch (\Throwable $e) {
            try {
                $reason = $this->extensions->isPluginActiveCommitted($slug) ? LifecycleJournal::NO_CHANGE : LifecycleJournal::PARTIAL;
            } catch (\Throwable) {
                $reason = LifecycleJournal::RECOVERY_REQUIRED;
            }

            $journal->finish($actor, 'plugin.deactivate', $slug, $operationId, false, $reason, ['stage' => $e instanceof \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed ? 'lifecycle_hook' : 'deactivate', 'error' => class_basename($e)]);

            throw $e;
        }

        // A false result means the plugin was not active: nothing changed. When the
        // outcome cannot be audited, the deactivation is not reported as a success.
        return $journal->finish($actor, 'plugin.deactivate', $slug, $operationId, $ok, $ok ? null : LifecycleJournal::NO_CHANGE) && $ok;
    }

    /**
     * Active plugins that require $slug, so it cannot be deactivated now.
     *
     * @return list<string>
     */
    public function deactivationBlockers(string $slug): array
    {
        return $this->extensions->isPluginActive($slug)
            ? $this->dependencies()->deactivationBlockersOf($slug)
            : [];
    }

    /**
     * Uninstall an INACTIVE plugin.
     *
     *   1. refuse: invalid slug / not installed / active / outside plugins/
     *      (the installer's delete guards), or an ACTIVE plugin requires it;
     *      purge also refuses when no runnable plugin uninstaller exists.
     *   2. `cms.plugin.before_uninstall` (plugin, purge_data) — observers only;
     *      a throwing listener never blocks.
     *   3. the plugin's own {@see PluginUninstaller} (manifest "uninstall"),
     *      while its files still exist. Purge mode: a failure ABORTS and keeps
     *      the files for a retry. Keep-data mode: a failure is a warning.
     *   4. remove the plugin directory and its published assets. A failure
     *      here is reported (purgedData tells whether the cleanup already ran);
     *      the plugin stays installed and inactive.
     *   5. `cms.plugin.after_uninstall` (plugin, purge_data) — the Plugin value
     *      was captured before removal; its path no longer exists and its own
     *      code is gone, so only other extensions can listen.
     *
     * Core never deletes plugin-owned data itself. A plugin whose manifest is
     * invalid, whose code cannot load or whose requirements are unmet can
     * still be removed without purging. Never throws, except that an authorization
     * refusal stays a refusal ({@see \TheNguyen\CMS\Security\SecurityInvariantViolation}).
     *
     * The security contract applies to the uninstall too: an
     * uninstall is the lifecycle `plugin.delete` operation (with or without purging data):
     * Super Administrator or trusted command, authorized up front and again under the plugin's
     * operation lock, and journaled (`started` before any change, the outcome after).
     */
    public function uninstall(string $slug, bool $purgeData = false, ?LifecycleActor $actor = null): PluginUninstallResult
    {
        LifecycleActor::authorize($actor, 'plugin.delete', $slug);

        try {
            // A purge runs the plugin's uninstaller, so it also takes the namespace lock shared by twins.
            return $this->exclusively($slug, fn (): PluginUninstallResult => $this->uninstallLocked($slug, $purgeData, $actor), runsCode: $purgeData);
        } catch (ExtensionInstallBusyException $e) {
            app(LifecycleJournal::class)->recordBusy($actor, 'plugin.delete', $slug);

            return PluginUninstallResult::refused($slug, $e->getMessage());
        }
    }

    /** Plugin code failed during this uninstall; thrown once the outcome is journaled. */
    private ?\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $deferredTaint = null;

    private function uninstallLocked(string $slug, bool $purgeData, LifecycleActor $actor): PluginUninstallResult
    {
        $this->deferredTaint = null;
        $result = $this->uninstallJournaled($slug, $purgeData, $actor);

        if ($this->deferredTaint !== null) {
            [$taint, $this->deferredTaint] = [$this->deferredTaint, null];

            throw $taint;
        }

        return $result;
    }

    private function uninstallJournaled(string $slug, bool $purgeData, LifecycleActor $actor): PluginUninstallResult
    {
        // Re-authorized under the lock, before the journal starts.
        LifecycleActor::authorize($actor, 'plugin.delete', $slug);

        $journal = app(LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, 'plugin.delete', $slug);
        } catch (AuditPersistenceException) {
            return PluginUninstallResult::refused($slug, 'The security audit is unavailable; nothing was changed.');
        }

        $stage = 'checks';
        $records = null; // the forgotten and kept migration record names of a purge, for the journal

        try {
            $result = $this->runUninstall($slug, $purgeData, $stage, $actor, $records);
        } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
            $journal->finish($actor, 'plugin.delete', $slug, $operationId, false, self::uninstallFailureReason($stage), ['stage' => $stage, 'purge_data' => $purgeData]);

            throw $e;
        } catch (\TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed $e) {
            // A plugin lifecycle listener threw: the process is tainted and the outcome is journaled.
            $journal->finish($actor, 'plugin.delete', $slug, $operationId, false, str_starts_with($stage, 'removed') ? LifecycleJournal::PARTIAL : self::uninstallFailureReason($stage), ['stage' => $e->stage === 'uninstaller' ? $stage : 'lifecycle_hook', 'purge_data' => $purgeData, 'error' => class_basename($e->getPrevious() ?? $e)]);

            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $journal->finish($actor, 'plugin.delete', $slug, $operationId, false, self::uninstallFailureReason($stage), ['stage' => $stage, 'purge_data' => $purgeData, 'error' => class_basename($e)] + ($records === null ? [] : ['migration_records' => self::journalRecords($records)]));

            return PluginUninstallResult::refused($slug, 'The plugin could not be uninstalled: an unexpected error occurred.');
        }

        $reason = $result->success
            ? ($stage === 'removed_with_residue' ? LifecycleJournal::PARTIAL : null)
            : self::uninstallFailureReason($stage);

        if (! $journal->finish($actor, 'plugin.delete', $slug, $operationId, $result->success, $reason, ['stage' => $stage, 'purge_data' => $purgeData, 'purged' => $result->purgedData] + ($records === null ? [] : ['migration_records' => self::journalRecords($records)])) && $result->success) {
            return new PluginUninstallResult(false, $slug, 'The plugin was uninstalled, but the security audit could not record it; review the plugin state.', removed: true, purgedData: $result->purgedData, warnings: $result->warnings);
        }

        return $result;
    }

    /**
     * The purge's migration records for the journal: both counts always, and the names (kept first) while they fit
     * in a fixed budget, so the audit row stays under its size limit and keeps its target.
     *
     * @param  array{forgotten: list<string>, kept: list<string>}  $records
     */
    private static function journalRecords(array $records): array
    {
        $out = ['forgotten' => count($records['forgotten']), 'kept' => count($records['kept']), 'kept_names' => [], 'forgotten_names' => []];
        $budget = 2048;
        foreach (['kept', 'forgotten'] as $kind) {
            foreach ($records[$kind] as $name) {
                // Measured as the audit encodes it (\uXXXX escapes): a non-ASCII name costs more than its UTF-8 length.
                $budget -= strlen((string) json_encode($name, JSON_UNESCAPED_SLASHES)) + 1;
                if ($budget < 0) {
                    break 2;
                }
                $out[$kind.'_names'][] = $name;
            }
        }
        $out['names_complete'] = $budget >= 0;

        return $out;
    }

    /** Journal reason of a failed uninstall by how far it got: checks change nothing; a started data cleanup is partial; a started removal needs recovery. */
    private static function uninstallFailureReason(string $stage): string
    {
        return match ($stage) {
            'checks' => LifecycleJournal::NO_CHANGE,
            'cleanup' => LifecycleJournal::PARTIAL,
            default => LifecycleJournal::RECOVERY_REQUIRED,
        };
    }

    /**
     * @param  string  $stage  progress marker for the lifecycle journal: checks → cleanup → remove → removed[_with_residue]
     */
    private function runUninstall(string $slug, bool $purgeData, string &$stage, LifecycleActor $actor, ?array &$records = null): PluginUninstallResult
    {
        /** @var ExtensionInstaller $installer */
        $installer = app('cms.extension_installer');

        $refusal = $installer->pluginDeletionRefusal($slug);
        if ($refusal !== null) {
            return PluginUninstallResult::refused($slug, $refusal);
        }

        $dependents = $this->dependencies()->activeDependentsOf($slug);
        if ($dependents !== []) {
            return PluginUninstallResult::refused($slug, 'Plugin "'.$slug.'" is required by the active plugin(s) "'.implode('", "', $dependents).'". Deactivate them first.');
        }

        $warnings = [];
        $inactiveDependents = $this->dependencies()->installedDependentsOf($slug);
        if ($inactiveDependents !== []) {
            $warnings[] = 'These installed plugins require "'.$slug.'" and cannot be activated without it: '.implode(', ', $inactiveDependents).'.';
        }

        // A folder whose manifest is invalid (or names another slug) has no
        // trustworthy Plugin identity: no hooks, no handler — files only.
        $plugin = $this->extensions->findPlugin($slug);
        if ($plugin !== null && $plugin->slug !== $slug) {
            $plugin = null;
        }

        // A purge runs the plugin's uninstaller: never while a twin owns the shared PHP namespace.
        $namespaceConflict = $purgeData && $plugin !== null ? $this->phpNamespaceConflict($plugin) : null;
        if ($namespaceConflict !== null) {
            return PluginUninstallResult::refused($slug, 'The data of plugin "'.$slug.'" cannot be purged now. '.$namespaceConflict);
        }

        [$handler, $handlerError] = $plugin !== null && $plugin->uninstaller !== null
            ? $this->resolveUninstaller($plugin)
            : [null, null];

        if ($purgeData) {
            $why = match (true) {
                $plugin === null => 'its manifest is missing or invalid',
                $plugin->uninstaller === null => 'it declares no uninstaller ("uninstall" in plugin.json)',
                $handler === null => (string) $handlerError,
                default => null,
            };

            if ($why !== null) {
                return PluginUninstallResult::refused($slug, 'The data of plugin "'.$slug.'" cannot be purged because '.$why.'. Uninstall it without purging data to remove its files; its data is then kept.');
            }
        } elseif ($handlerError !== null) {
            $warnings[] = 'The plugin cleanup did not run: '.$handlerError.'.';
        }

        // A purge (data cleanup + migration records) never runs beside a migrate command or another installation.
        if ($purgeData) {
            try {
                ExtensionInstallTransaction::enterMigrationRun();
            } catch (ExtensionInstallBusyException $e) {
                return PluginUninstallResult::refused($slug, $e->getMessage());
            }
        }

        try {
            if ($plugin !== null) {
                $this->beforeUninstall($plugin, $purgeData);
            }

            $purged = false;

            if ($handler !== null && $plugin !== null) {
                $stage = 'cleanup';
                \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$slug, 'uninstaller');

                try {
                    $handler->uninstall($plugin, $purgeData);
                    $purged = $purgeData;
                } catch (\Throwable $e) {
                    // The uninstaller is plugin code (Fault Isolation §3.2): the process is tainted and the
                    // failure is rethrown once the outcome is journaled (uninstallLocked). Purge: nothing is
                    // removed, the files stay for a retry in a new process. Keep data: the files are still
                    // removed (removing a broken plugin is the remedy), then the process stops.
                    $this->deferredTaint = \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$slug, 'uninstaller', $e);

                    if ($purgeData) {
                        return new PluginUninstallResult(false, $slug, 'The data cleanup of plugin "'.$slug.'" failed ('.class_basename($e).'). Nothing was removed and its files were kept so the cleanup can be retried.', warnings: $warnings);
                    }

                    $warnings[] = 'The plugin cleanup failed and was skipped ('.class_basename($e).').';
                } finally {
                    \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
                }
            }

            // The plugin's data is gone: forget its migration records so a reinstall recreates its schema.
            if ($purged && $plugin !== null) {
                try {
                    $records = $this->database->forgetPurgedMigrations($plugin, $this->extensions->plugins());
                } catch (\Throwable $e) {
                    report($e);

                    return new PluginUninstallResult(false, $slug, 'The data of plugin "'.$slug.'" was purged, but its migration records could not be cleared ('.self::describe($e).'). Its files were kept; retry the purge.', purgedData: true, warnings: $warnings);
                }

                if ($records['kept'] !== []) {
                    $warnings[] = 'These migration records were kept because their owner is ambiguous (Core or another plugin ships, or the database already records, a migration with an equal name): '.implode(', ', $records['kept']).'.';
                }
            }
        } finally {
            if ($purgeData) {
                ExtensionInstallTransaction::leaveMigrationRun();
            }
        }

        $stage = 'remove';
        $deleted = $installer->deletePluginDirectory($slug, $actor);

        if (! $deleted->success) {
            return new PluginUninstallResult(
                false,
                $slug,
                ($purged ? 'The plugin data was purged, but its files were not removed: ' : 'The plugin files were not removed: ').$deleted->message,
                removed: false,
                purgedData: $purged,
                warnings: $warnings,
            );
        }

        // The directory is gone; a published-asset purge failure is reported, not ignored.
        $stage = $deleted->warnings !== [] ? 'removed_with_residue' : 'removed';
        $warnings = array_merge($warnings, $deleted->warnings);

        if ($plugin !== null) {
            $this->afterUninstall($plugin, $purgeData);
        }

        return new PluginUninstallResult(
            true,
            $slug,
            'Plugin "'.$slug.'" uninstalled'.($purged ? ' and its data purged.' : '; its data was kept.'),
            removed: true,
            purgedData: $purged,
            warnings: $warnings,
        );
    }

    /**
     * The plugin's declared uninstaller, or the reason it cannot run. The class
     * must live under the plugin's own `Plugins\{StudlySlug}\` namespace (a
     * manifest can never point Core at another class) and implement the contract.
     *
     * @return array{0: ?PluginUninstaller, 1: ?string}
     */
    private function resolveUninstaller(Plugin $plugin): array
    {
        $class = ltrim((string) $plugin->uninstaller, '\\');
        $prefix = 'Plugins\\'.Str::studly($plugin->slug).'\\';

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $class) !== 1 || ! str_starts_with($class, $prefix) || $class === $prefix) {
            return [null, 'the declared uninstaller must be a class in the plugin namespace "'.$prefix.'"'];
        }

        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'uninstaller');

        try {
            $this->extensions->ensurePluginAutoload($plugin);

            if (! class_exists($class)) {
                return [null, 'the declared uninstaller class '.$class.' was not found'];
            }

            if (! is_subclass_of($class, PluginUninstaller::class)) {
                return [null, 'the declared uninstaller class '.$class.' does not implement '.PluginUninstaller::class];
            }

            // The class must come from THIS plugin's src/ (two slugs can share a
            // studly namespace, e.g. "foo-bar" and "foo_bar").
            $file = (new \ReflectionClass($class))->getFileName();
            $src = realpath($plugin->srcPath());
            $real = is_string($file) ? realpath($file) : false;
            if ($src === false || $real === false || ! str_starts_with(strtolower($real), strtolower($src.DIRECTORY_SEPARATOR))) {
                return [null, 'the declared uninstaller class '.$class.' is not loaded from the plugin\'s own src/ directory'];
            }

            return [app()->make($class), null];
        } catch (\Throwable $e) {
            // Loading the class ran plugin code that failed: taint (Fault Isolation §3.2), rethrown after the
            // outcome is journaled. A broken plugin can still be removed without purging.
            $this->deferredTaint = \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'uninstaller', $e);

            return [null, 'the declared uninstaller class '.$class.' could not be loaded ('.class_basename($e).')'];
        } finally {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
        }
    }

    /** A short, path-free description of a plugin-side failure for the operator. */
    private static function describe(\Throwable $e): string
    {
        $message = (string) preg_replace('/\s+/', ' ', $e->getMessage());
        $message = str_replace([base_path(), str_replace('\\', '/', base_path())], '[path]', $message);

        return class_basename($e).': '.mb_substr($message, 0, 200);
    }

    /**
     * Re-run installation for an already-discovered plugin without changing its
     * active state — the "Run Installation" action for a plugin whose database
     * install previously failed.
     */
    public function install(string $slug, ?LifecycleActor $actor = null): PluginActivationResult
    {
        // Runs the plugin's migrations and seeders.
        LifecycleActor::authorize($actor, 'plugin.install', $slug);

        try {
            return $this->exclusively($slug, runsCode: true, operation: function () use ($slug, $actor): PluginActivationResult {
                // Re-authorized at the final boundary, under the lock.
                LifecycleActor::authorize($actor, 'plugin.install', $slug);

                return $this->installUnlocked($slug);
            });
        } catch (ExtensionInstallBusyException $e) {
            // Auditable like the other lifecycle refusals (TD-CORE-035): one terminal BUSY row, never `started`.
            app(LifecycleJournal::class)->recordBusy($actor, 'plugin.install', $slug);

            return PluginActivationResult::failed($slug, $e->getMessage());
        }
    }

    /**
     * The per-plugin operation lock shared with the installer.
     *
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    private function exclusively(string $slug, \Closure $operation, bool $runsCode = false): mixed
    {
        // Operations that run plugin code also hold the lock of the PHP namespace the slug shares with its
        // twins, so two twins can never pass the namespace check below at the same time.
        $locks = $runsCode ? [$slug, PluginIdentity::phpNamespaceLock($slug)] : [$slug];

        return ExtensionInstallTransaction::exclusively((string) config('cms.paths.plugins', base_path('plugins')), $locks, $operation);
    }

    /**
     * Why this plugin's code must not run now: an active plugin already uses the same PHP namespace
     * (`ex-plug`, `ex_plug` and `explug` all name `Plugins\ExPlug\`). Checked under the namespace lock.
     */
    private function phpNamespaceConflict(Plugin $plugin): ?string
    {
        // Read the plugins directory afresh under the lock: another process may have installed a twin.
        $this->extensions->flushRegistry();
        $conflicts = array_values(array_filter(
            PluginIdentity::phpNamespaceConflicts($plugin->slug, PluginIdentity::usesPhpNamespace($plugin), $this->extensions->plugins()),
            fn (string $other): bool => $this->extensions->isPluginActiveCommitted($other),
        ));

        if ($conflicts !== []) {
            return 'The plugin uses the PHP namespace '.PluginIdentity::phpNamespace($plugin->slug)
                .' of the active plugin "'.$conflicts[0].'". Two plugins cannot share it; deactivate "'.$conflicts[0].'" first.';
        }

        // A long-running process (worker, CLI batch) may still hold a twin's loaded classes, which cannot be unloaded.
        $loaded = $this->extensions->phpNamespaceLoadedByOther($plugin);

        return $loaded === null ? null : 'The PHP namespace '.PluginIdentity::phpNamespace($plugin->slug)
            .' is still loaded for the plugin "'.$loaded.'" in this process. Retry in a new request.';
    }

    private function installUnlocked(string $slug): PluginActivationResult
    {
        $plugin = $this->extensions->findPlugin($slug);

        if ($plugin === null) {
            return PluginActivationResult::invalid($slug, 'The plugin is missing or has an invalid manifest.');
        }

        $conflict = $this->phpNamespaceConflict($plugin);

        if ($conflict !== null) {
            return PluginActivationResult::invalid($slug, $conflict);
        }

        $this->extensions->ensurePluginAutoload($plugin);

        $result = $this->database->install($plugin);

        if (! $result->ok) {
            $this->guard->recordError($slug, $result->error);

            return PluginActivationResult::failed($slug, $result->error, $result->ranMigrations);
        }

        $this->guard->clearError($slug);
        $this->markPermissionSyncPending($slug);

        return PluginActivationResult::activated($slug, $result);
    }

    // -----------------------------------------------------------------
    // Permission persistence
    // -----------------------------------------------------------------

    private const PERMISSION_SYNC_KEY = 'extensions.permission_sync_pending';

    /**
     * Persist the registered permission definitions of every ACTIVE plugin that
     * was activated, re-activated or re-installed since the last boot. Its
     * provider only registers definitions on a request where it is active, so
     * this runs at boot after providers registered. Idempotent; persists only the
     * plugin's own slugs; never grants, revokes or deletes anything. A plugin is
     * dropped from the pending list only once its persistence succeeded.
     *
     * @return array<string, list<string>> plugin slug => persisted permission slugs
     */
    public function syncPendingPermissions(): array
    {
        $pending = settings(self::PERMISSION_SYNC_KEY, []);

        if (! is_array($pending) || $pending === []) {
            return [];
        }

        /** @var PermissionManager $permissions */
        $permissions = app('cms.permission');
        $done = [];
        $remaining = [];

        foreach (array_unique(array_filter($pending, 'is_string')) as $slug) {
            if (! $this->extensions->isPluginActive($slug)) {
                continue; // deactivated meanwhile: nothing registered, drop it
            }

            try {
                $done[$slug] = $permissions->persistOwnedBy($slug);
            } catch (\Throwable $e) {
                report($e);
                $remaining[] = $slug;
            }
        }

        // Drop only what this run resolved; a slug marked meanwhile stays.
        $resolved = array_values(array_diff(array_unique(array_filter($pending, 'is_string')), $remaining));
        $this->mutatePermissionSyncPending(static fn (array $current): ?array => array_intersect($current, $resolved) === []
            ? null
            : array_values(array_diff($current, $resolved)));

        return $done;
    }

    private function markPermissionSyncPending(string $slug): void
    {
        try {
            $this->mutatePermissionSyncPending(static fn (array $pending): ?array => in_array($slug, $pending, true) ? null : [...$pending, $slug]);
        } catch (\Throwable $e) {
            report($e); // never fails an activation; the next activation retries
        }
    }

    /**
     * Read-modify-write of the pending list on its committed
     * value under the extension-state lock.
     *
     * @param  \Closure(list<string>): ?array<int, string>  $mutate  null = no change
     */
    private function mutatePermissionSyncPending(\Closure $mutate): void
    {
        \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, function () use ($mutate): void {
            $pending = settings()->readCommitted(self::PERMISSION_SYNC_KEY, []);
            $next = $mutate(is_array($pending) ? array_values(array_filter($pending, 'is_string')) : []);

            if ($next !== null) {
                $this->storePermissionSyncPending($next);
            }
        });
    }

    /** @param  array<int, string>  $slugs */
    private function storePermissionSyncPending(array $slugs): void
    {
        settings()->writeProtected(\TheNguyen\CMS\Security\Settings\ProtectedSettingGrant::issue(), self::PERMISSION_SYNC_KEY, array_values($slugs), 'array', [
            'is_public' => false,
            'autoload' => true,
            'description' => 'Plugins whose permission definitions await persistence',
        ]);
    }

    // -----------------------------------------------------------------
    // Lifecycle hook seams (upgrade seams are not called by Core yet)
    // -----------------------------------------------------------------

    protected function beforeActivate(Plugin $plugin): void
    {
        $this->fireLifecycle('before_activate', $plugin);
    }

    protected function afterActivate(Plugin $plugin): void
    {
        $this->fireLifecycle('after_activate', $plugin);
    }

    protected function beforeDeactivate(Plugin $plugin): void
    {
        $this->fireLifecycle('before_deactivate', $plugin);
    }

    protected function afterDeactivate(Plugin $plugin): void
    {
        $this->fireLifecycle('after_deactivate', $plugin);
    }

    protected function beforeUpgrade(Plugin $plugin): void
    {
        $this->fireLifecycle('before_upgrade', $plugin);
    }

    protected function afterUpgrade(Plugin $plugin): void
    {
        $this->fireLifecycle('after_upgrade', $plugin);
    }

    protected function beforeUninstall(Plugin $plugin, bool $purgeData = false): void
    {
        $this->fireLifecycle('before_uninstall', $plugin, $purgeData);
    }

    protected function afterUninstall(Plugin $plugin, bool $purgeData = false): void
    {
        $this->fireLifecycle('after_uninstall', $plugin, $purgeData);
    }

    /**
     * Fire a generic lifecycle action (`cms.plugin.<event>`). Listeners are extension code
     * (Fault Isolation §3.2, NF-7i): a Throwable taints the process and propagates. A `before_*`
     * failure aborts the operation before any state change; an `after_*` failure leaves the
     * committed state and is journaled `partial` by the caller. Never caught and continued.
     */
    private function fireLifecycle(string $event, Plugin $plugin, mixed ...$arguments): void
    {
        if (! app()->bound('cms.hooks')) {
            return;
        }

        \TheNguyen\CMS\FaultIsolation\ExtensionTaint::enter('plugin:'.$plugin->slug, 'lifecycle_hook:'.$event);

        try {
            app('cms.hooks')->doActionStrict('cms.plugin.'.$event, $plugin, ...$arguments);
        } catch (\Throwable $e) {
            throw \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed::during('plugin:'.$plugin->slug, 'lifecycle_hook:'.$event, $e);
        } finally {
            \TheNguyen\CMS\FaultIsolation\ExtensionTaint::leave();
        }
    }
}
