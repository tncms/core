<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use TheNguyen\CMS\Exceptions\ExtensionInstallBusyException;
use TheNguyen\CMS\PackageTrust\ManualInstallDecision;
use TheNguyen\CMS\PackageTrust\ManualInstallTrustGate;
use TheNguyen\CMS\PackageTrust\PackageTrustMode;
use TheNguyen\CMS\Security\AuditPersistenceException;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\LifecycleJournal;
use TheNguyen\CMS\Support\AssetPublishResult;
use TheNguyen\CMS\Support\InstallResult;
use TheNguyen\CMS\Support\PluginIdentity;
use ZipArchive;

/**
 * Theme/Plugin ZIP Installer (v1.0.0-beta.2).
 *
 * Safe, local-upload-only installation of themes and plugins from a `.zip`.
 * Everything happens in a throwaway temp directory under
 * `storage/app/tncms-installer/{random}`; nothing is ever extracted directly
 * into `themes/` or `plugins/`. Only after the archive passes every security and
 * manifest check is the detected root folder moved into its final destination.
 * The temp directory is always cleaned up (success or failure), and no raw
 * exception ever reaches the UI — every path returns an {@see InstallResult}.
 *
 * Out of scope for this phase (deliberately not implemented): remote-URL install,
 * CLI install, marketplace, license manager, file editors, auto-update. The
 * installer never boots, activates, or executes extension code — a freshly
 * installed plugin/theme appears in its manager page as **inactive**.
 */
class ExtensionInstaller
{
    /**
     * Reserved slugs that must never become a theme/plugin folder name.
     *
     * Two groups, both blocked identically:
     *   - Laravel application roots a malicious/buggy slug must never collide
     *     with or shadow: vendor, storage, bootstrap, public, app, config,
     *     resources, routes, database.
     *   - CMS-internal names: admin, themes, plugins, core.
     *
     * Note these guard the *manifest slug* (which becomes the destination folder
     * name); they are independent of the configured themes/ and plugins/ roots,
     * which are resolved internally and never derived from user input.
     */
    private const RESERVED_SLUGS = [
        // Laravel application roots.
        'vendor', 'storage', 'bootstrap', 'public', 'app',
        'config', 'resources', 'routes', 'database',
        // CMS-internal names.
        'admin', 'themes', 'plugins', 'core',
    ];

    /** Hard limits to blunt zip-bomb style archives (simple, practical). */
    private const MAX_ENTRIES = 5000;

    private const MAX_TOTAL_BYTES = 104_857_600; // 100 MB uncompressed

    /** Journal: a delete reached the irreversible removal step. */
    private bool $deletionStarted = false;

    /** Journal: a deleted plugin's public assets could not be purged. */
    private bool $assetPurgeFailed = false;

    /** Journal: the promoted files of an install were committed. */
    private bool $installCommitted = false;

    public function __construct(
        private readonly ExtensionManager $extensions,
        private readonly ThemeManager $themes,
        private readonly PluginAssetPublisher $assetPublisher = new PluginAssetPublisher(),
        private readonly ExtensionInstallFilesystem $fs = new ExtensionInstallFilesystem(),
        private readonly ManualInstallTrustGate $trustGate = new ManualInstallTrustGate(),
    ) {
    }

    /**
     * True when the installer can run at all (the PHP zip extension is present).
     * Used by /cms-health; never throws.
     */
    public function isReady(): bool
    {
        return extension_loaded('zip') && class_exists(ZipArchive::class);
    }

    /**
     * @param  string|null  $attestation  optional C-3 attestation sidecar JSON supplied with the upload
     * @param  string|null  $confirmedSha256  Super Admin override for an UNSIGNED / UNKNOWN_SIGNER package:
     *                                        the sha256 of the exact bytes accepted for THIS attempt only
     */
    public function installPluginFromZip(string $zipPath, bool $overwrite = false, ?LifecycleActor $actor = null, ?string $attestation = null, ?string $confirmedSha256 = null): InstallResult
    {
        // Install and update (overwrite) are Super Administrator only.
        LifecycleActor::authorize($actor, $overwrite ? 'plugin.update' : 'plugin.install', basename($zipPath));

        $operation = $overwrite ? 'plugin.update' : 'plugin.install';

        return $this->journaledZip($actor, $operation, 'plugin', $zipPath, fn (): InstallResult => $this->install('plugin', 'plugin.json', $zipPath, $overwrite, static fn (string $slug) => LifecycleActor::authorize($actor, $operation, $slug), $attestation, $confirmedSha256, $actor));
    }

    /** @see installPluginFromZip() */
    public function installThemeFromZip(string $zipPath, bool $overwrite = false, ?LifecycleActor $actor = null, ?string $attestation = null, ?string $confirmedSha256 = null): InstallResult
    {
        // Install and update (overwrite) are Super Administrator only.
        LifecycleActor::authorize($actor, $overwrite ? 'theme.update' : 'theme.install', basename($zipPath));

        $operation = $overwrite ? 'theme.update' : 'theme.install';

        return $this->journaledZip($actor, $operation, 'theme', $zipPath, fn (): InstallResult => $this->install('theme', 'theme.json', $zipPath, $overwrite, static fn (string $slug) => LifecycleActor::authorize($actor, $operation, $slug), $attestation, $confirmedSha256, $actor));
    }

    /** The package-trust enforcement state that governs manual installs (for the admin UI). */
    public function trustMode(): PackageTrustMode
    {
        return $this->trustGate->mode();
    }

    /**
     * Permanently delete an installed (inactive) plugin through the plugin
     * uninstall lifecycle, keeping its data:
     * dependency protection, `cms.plugin.before_uninstall`, the plugin's own
     * uninstaller (purge_data = false), removal, `cms.plugin.after_uninstall`.
     * Use PluginLifecycleManager::uninstall() to purge data.
     *
     * Authorized as `plugin.delete` (Super Administrator or trusted command); the uninstall
     * lifecycle re-authorizes, journals and removes under the plugin's operation lock.
     */
    public function deletePlugin(string $slug, ?LifecycleActor $actor = null): InstallResult
    {
        LifecycleActor::authorize($actor, 'plugin.delete', $slug);

        return app('cms.plugin_lifecycle')->uninstall($slug, false, $actor)->toInstallResult();
    }

    /**
     * Why an installed plugin's directory may not be removed right now, or null
     * when it may (slug, existence, path containment, inactive). Never throws.
     */
    public function pluginDeletionRefusal(string $slug): ?string
    {
        try {
            $refusal = $this->deletionRefusal('plugin', $slug);

            return is_string($refusal) ? $refusal : null;
        } catch (\Throwable $e) {
            return $this->operatorFailure('Deletion failed', $e);
        }
    }

    /**
     * Remove an inactive plugin's directory and its published assets — the raw
     * removal step of the uninstall lifecycle.
     *
     * @internal Called by PluginLifecycleManager::uninstall() only, which holds the
     *           plugin's operation lock and journals the delete; it runs no
     *           lifecycle and no dependency protection. Use deletePlugin() or
     *           the lifecycle instead.
     */
    public function deletePluginDirectory(string $slug, ?LifecycleActor $actor = null): InstallResult
    {
        // A public removal step must not bypass the Super Administrator rule for executable code; the lifecycle
        // passes its already-authorized actor, any other caller without a Super Administrator / trusted actor is refused.
        LifecycleActor::authorize($actor, 'plugin.delete', $slug);

        return $this->delete('plugin', $slug);
    }

    /**
     * Permanently delete an installed (non-active) theme's directory.
     */
    public function deleteTheme(string $slug, ?LifecycleActor $actor = null): InstallResult
    {
        LifecycleActor::authorize($actor, 'theme.delete', $slug);

        return $this->deleteExclusively($actor, 'theme', $slug);
    }

    /**
     * Run an authorized install, update or delete under the
     * lifecycle journal. `started` is committed first (no audit, no change); the
     * terminal row follows the result:
     *  - success: succeeded (`partial` when a post-commit step left residue);
     *  - `rollback_incomplete` or a delete that failed after removal began:
     *    failed / recovery_required (residue kept for the operator);
     *  - any other failure: failed / no_change (the pipelines change nothing then).
     * A result whose outcome could not be audited is never returned as a success.
     *
     * @param  'plugin'|'theme'  $type
     * @param  \Closure(): InstallResult  $run
     */
    private function journaled(LifecycleActor $actor, string $operation, string $type, string $target, \Closure $run): InstallResult
    {
        $journal = app(LifecycleJournal::class);

        try {
            $operationId = $journal->begin($actor, $operation, $target);
        } catch (AuditPersistenceException) {
            return InstallResult::failure($type, 'The security audit is unavailable; nothing was changed.', [LifecycleJournal::AUDIT_INCOMPLETE]);
        }

        $this->deletionStarted = false;
        $this->assetPurgeFailed = false;
        $this->installCommitted = false;

        try {
            $result = $run();
        } catch (\Throwable $e) {
            $journal->finish($actor, $operation, $target, $operationId, false, $this->deletionStarted || $this->installCommitted ? LifecycleJournal::RECOVERY_REQUIRED : LifecycleJournal::NO_CHANGE, ['error' => class_basename($e)]);

            throw $e;
        }

        $reason = match (true) {
            $result->success => $this->assetPurgeFailed ? LifecycleJournal::PARTIAL : null,
            in_array('rollback_incomplete', $result->errors, true), $this->deletionStarted => LifecycleJournal::RECOVERY_REQUIRED,
            // The new files were promoted and committed; a later step failed (D review R4).
            $this->installCommitted => LifecycleJournal::PARTIAL,
            default => LifecycleJournal::NO_CHANGE,
        };
        $details = ['slug' => $result->slug, 'warnings' => count($result->warnings)];

        if (! $journal->finish($actor, $operation, $target, $operationId, $result->success, $reason, $details) && $result->success) {
            return InstallResult::failure(
                $type,
                ucfirst($type).' operation completed, but the security audit could not record it; review the '.$type.' before relying on it.',
                [LifecycleJournal::AUDIT_INCOMPLETE],
                $result->slug,
            );
        }

        return $result;
    }

    /**
     * The journal target of a ZIP install is the archive
     * name (the slug is known only after extraction), so the journal runs under a lock keyed by
     * that target; the slug lock is still taken by the install transaction.
     *
     * @param  'plugin'|'theme'  $type
     */
    private function journaledZip(LifecycleActor $actor, string $operation, string $type, string $zipPath, \Closure $run): InstallResult
    {
        try {
            return ExtensionInstallTransaction::exclusively($this->typeRoot($type).'#archive', [basename($zipPath)], fn (): InstallResult => $this->journaled($actor, $operation, $type, basename($zipPath), $run));
        } catch (ExtensionInstallBusyException $e) {
            app(LifecycleJournal::class)->recordBusy($actor, $operation, basename($zipPath));

            return InstallResult::failure($type, $e->getMessage(), [], null);
        }
    }

    /**
     * The deletion (journal included) runs under the
     * extension's operation lock, so an activation, switch or update cannot start between the
     * active check and the removal.
     *
     * @param  'plugin'|'theme'  $type
     */
    private function deleteExclusively(LifecycleActor $actor, string $type, string $slug): InstallResult
    {
        try {
            return ExtensionInstallTransaction::exclusively(
                $this->typeRoot($type),
                [$slug],
                function () use ($actor, $type, $slug): InstallResult {
                    // Re-authorized under the lock, before the journal starts.
                    LifecycleActor::authorize($actor, $type.'.delete', $slug);

                    return $this->journaled($actor, $type.'.delete', $type, $slug, fn (): InstallResult => $this->delete($type, $slug));
                },
            );
        } catch (ExtensionInstallBusyException $e) {
            app(LifecycleJournal::class)->recordBusy($actor, $type.'.delete', $slug);

            return InstallResult::failure($type, $e->getMessage(), [], $slug);
        }
    }

    /**
     * Shared, safe delete pipeline for both extension types.
     *
     * The slug is validated and the path is resolved *internally* from the
     * configured root (the UI never supplies a path). A realpath containment
     * check is the final defense-in-depth guard before anything is removed: the
     * resolved directory must live strictly inside themes/ or plugins/. Active
     * extensions are refused, the last remaining theme is refused, and no raw
     * exception ever reaches the UI.
     *
     * @param  'plugin'|'theme'  $type
     */
    private function delete(string $type, string $slug): InstallResult
    {
        try {
            $refusal = $this->deletionRefusal($type, $slug);

            if (is_string($refusal)) {
                return InstallResult::failure($type, $refusal, [], $slug);
            }

            $realDest = $refusal[0];

            // 5. Remove the directory recursively. From here a failure can leave a
            //    partly removed directory (no backup): recovery required.
            $this->deletionStarted = true;

            if (! File::deleteDirectory($realDest)) {
                return InstallResult::failure($type, "The {$type} directory could not be deleted.", [], $slug);
            }

            // 5a. Remove the plugin's OWNED published public assets (public/vendor/<slug>). Safe no-op
            //     when it published none; only the plugin's own slug namespace is ever touched.
            $warnings = [];

            if ($type === 'plugin' && $this->assetPublisher->purge($slug)->status === AssetPublishResult::FAILED) {
                // Reported, not ignored. The plugin is deleted; its public assets remain.
                $this->assetPurgeFailed = true;
                $warnings[] = 'The published public assets of the plugin could not be removed.';
            }

            $this->refreshDiscovery();

            return InstallResult::ok($type, $slug, $realDest, ucfirst($type) . " \"{$slug}\" deleted.", $warnings);
        } catch (\Throwable $e) {
            return InstallResult::failure($type, $this->operatorFailure('Deletion failed', $e), [], $slug);
        }
    }

    /**
     * Steps 1–4 of the delete pipeline: the refusal message, or [realpath] when
     * the directory may be removed.
     *
     * @param  'plugin'|'theme'  $type
     * @return string|array{0: string}
     */
    private function deletionRefusal(string $type, string $slug): string|array
    {
        // 1. Strict slug validation (blocks "..", "/", "\\", uppercase, etc.).
        $slugError = $this->validateSlug($slug);
        if ($slugError !== null) {
            return $slugError;
        }

        // 2. Resolve the path internally — never from the caller.
        $root = $this->typeRoot($type);
        $destination = $root . DIRECTORY_SEPARATOR . $slug;

        if (! File::isDirectory($destination)) {
            return ucfirst($type) . " \"{$slug}\" is not installed.";
        }

        // 3. realpath containment guard: resolved dir must be strictly inside
        //    the type root (never the root itself, never outside it).
        $realRoot = realpath($root);
        $realDest = realpath($destination);

        if ($realRoot === false || $realDest === false
            || $realDest === $realRoot
            || ! str_starts_with($realDest, $realRoot . DIRECTORY_SEPARATOR)) {
            return "Refused to delete: the resolved path is outside the {$type}s directory.";
        }

        // 4. Active-extension protection.
        if ($type === 'plugin') {
            if ($this->isPluginActiveSafe($slug)) {
                return 'Deactivate the plugin before deleting it.';
            }
        } else {
            // The stored (committed) or the effective active theme.
            if ($this->isThemeActiveSafe($slug)) {
                return 'Activate another theme before deleting this one.';
            }

            // Never leave the CMS with zero valid themes.
            if (count($this->themes->all()) <= 1) {
                return 'Cannot delete the only installed theme.';
            }

            // Active-child parent protection (EG-6, §24): refuse to delete a
            // theme that the currently active child theme depends on as a
            // parent — removing it would break the live hierarchy.
            if ($this->themes->activeDependentsOf($slug) !== []) {
                return 'The active theme depends on this theme as its parent. Switch themes before deleting it.';
            }
        }

        return [$realDest];
    }

    /**
     * Shared install pipeline for both extension types.
     *
     * @param  'plugin'|'theme'  $type
     * @param  \Closure(string): void  $authorizeLocked  the final authorization,
     *                                                 run once the slug lock is held and before any mutation
     */
    private function install(string $type, string $manifestFile, string $zipPath, bool $overwrite, \Closure $authorizeLocked, ?string $attestation = null, ?string $confirmedSha256 = null, ?LifecycleActor $actor = null): InstallResult
    {
        if (! $this->isReady()) {
            return InstallResult::failure($type, 'The PHP "zip" extension is not available on this server.');
        }

        $zipError = $this->validateZipFile($zipPath);
        if ($zipError !== null) {
            return InstallResult::failure($type, $zipError);
        }

        $tempDir = $this->makeTempDir();
        // Installer-owned private copy: the ONLY bytes that are verified and extracted (never the upload path).
        $stagedZip = $tempDir . '.package.zip';
        $zip = null;

        try {
            // 0. Package trust gate, before any extraction: stage the
            //    upload privately, let the trust verifier + the manual-install policy decide on THOSE bytes, then re-check
            //    the digest so the bytes extracted are exactly the bytes verified (TOCTOU).
            if (! @copy($zipPath, $stagedZip)) {
                return InstallResult::failure($type, 'The uploaded file could not be staged for installation.');
            }
            @chmod($stagedZip, 0400); // read-only for the rest of this attempt (defence in depth)

            $decision = $this->trustGate->evaluate($type, $stagedZip, $attestation, $confirmedSha256, $actor);
            if (! $decision->allowed()) {
                return $this->trustFailure($type, $decision);
            }

            if ($decision->sha256() !== null && ! hash_equals($decision->sha256(), (string) hash_file('sha256', $stagedZip))) {
                return $this->trustFailure($type, $decision->denied('package_changed_after_verification'));
            }

            // 1. Open + validate every entry name BEFORE writing anything to disk.
            $zip = new ZipArchive();
            if ($zip->open($stagedZip) !== true) {
                return InstallResult::failure($type, 'The uploaded file could not be opened as a ZIP archive.');
            }

            $entryError = $this->validateZipEntries($zip);
            if ($entryError !== null) {
                $zip->close();

                return InstallResult::failure($type, $entryError);
            }

            // 2. Safe to extract — all entry names are relative and in-bounds.
            $extracted = $zip->extractTo($tempDir);
            $zip->close();

            if (! $extracted) {
                return InstallResult::failure($type, 'The ZIP archive could not be extracted.');
            }

            // 3. Post-extraction symlink guard (caught here even if the OS created one).
            if ($this->containsSymlink($tempDir)) {
                return InstallResult::failure($type, 'The archive contains symbolic links, which are not allowed.');
            }

            // 4. Locate the single manifest (supports root-folder and flat layouts).
            $manifests = $this->findManifests($tempDir, $manifestFile);

            if ($manifests === []) {
                return InstallResult::failure($type, "The archive does not contain a {$manifestFile} file.");
            }

            if (count($manifests) > 1) {
                return InstallResult::failure($type, "The archive contains multiple {$manifestFile} files and is ambiguous.");
            }

            $sourceRoot = dirname($manifests[0]);

            // 5. Validate the manifest contents.
            $data = $this->readManifest($manifests[0]);
            if ($data === null) {
                return InstallResult::failure($type, "The {$manifestFile} file is not valid JSON.");
            }

            $manifestErrors = $this->manifestErrors($data);
            if ($manifestErrors !== []) {
                return InstallResult::failure(
                    $type,
                    'The manifest is missing required field(s): ' . implode(', ', $manifestErrors) . '.',
                    $manifestErrors,
                );
            }

            $slug = (string) $data['slug'];
            $slugError = $this->validateSlug($slug);
            if ($slugError !== null) {
                return InstallResult::failure($type, $slugError, [], $slug);
            }

            // NF-3: a Core-owned slug (the `default` theme, and every slug the installed release
            // manifest names Core-owned) is never installed or overwritten from a ZIP.
            if (app('cms.core_owned_extensions')->isReserved($type, $slug)) {
                return InstallResult::failure($type, "The {$type} slug \"{$slug}\" is owned by TN CMS Core and cannot be installed or overwritten from a package.", [], $slug);
            }

            // 5a. A trusted package's extracted manifest must be exactly the identity C-3 verified.
            $verified = $decision->result?->classification->isTrusted() ? $decision->result->identity : null;
            if ($verified !== null && ($verified->type !== $type || $verified->slug !== $slug || $verified->version !== (string) $data['version'])) {
                return $this->trustFailure($type, $decision->denied('manifest_identity_mismatch'));
            }

            // 6. Type-specific structural checks + collect non-fatal warnings.
            $warnings = [];
            $structureError = $type === 'theme'
                ? $this->themeStructureError($sourceRoot)
                : $this->pluginStructureError($sourceRoot, $data, $warnings);

            if ($structureError !== null) {
                return InstallResult::failure($type, $structureError, [], $slug);
            }

            // 6a. Preflight the declared public-asset source on the EXTRACTED candidate, before
            //     anything live is touched (same validator the publisher uses).
            if ($type === 'plugin') {
                try {
                    $this->assetPublisher->sourceFor($sourceRoot, $slug, $data);
                } catch (\Throwable $e) {
                    return InstallResult::failure($type, $this->safeMessage($e->getMessage()), [], $slug);
                }
            }

            // 7. Lock the slug, then apply the overwrite policy — still before any mutation.
            $destination = $this->destinationPath($type, $slug);

            try {
                $txn = ExtensionInstallTransaction::begin($this->fs, $this->typeRoot($type), $slug);
            } catch (ExtensionInstallBusyException $e) {
                return InstallResult::failure($type, $e->getMessage(), [], $slug);
            }

            try {
                $authorizeLocked($slug);
            } catch (\Throwable $e) {
                $txn->rollback();

                throw $e;
            }

            $identityRefusal = null;
            if ($type === 'plugin') {
                try {
                    // Twins serialize on one namespace lock, so two of them can never pass the check below together.
                    $txn->lockAlso(PluginIdentity::phpNamespaceLock($slug));
                    $identityRefusal = $this->pluginIdentityRefusal($slug, $sourceRoot, $data, File::isDirectory($destination));
                } catch (ExtensionInstallBusyException $e) {
                    $identityRefusal = $e->getMessage();
                }
            }
            if ($identityRefusal !== null) {
                $txn->rollback();

                return InstallResult::failure($type, $identityRefusal, [], $slug);
            }

            // T13 closure (TC1): the COMMITTED active state is evaluated whether or not the destination
            // exists. A configured-active slug whose files are missing is never reinstalled into a live
            // state; the operator reconciles (deactivates) or switches theme first.
            if (! File::isDirectory($destination) && $this->isCommittedActive($type, $slug)) {
                $txn->rollback();

                return InstallResult::failure($type, $type === 'theme'
                    ? "The theme \"{$slug}\" is configured active but its files are missing. Switch the active theme first."
                    : "The plugin \"{$slug}\" is configured active but its files are missing. Deactivate it first.", [], $slug);
            }

            if (File::isDirectory($destination)) {
                $refusal = ! $overwrite
                    ? ucfirst($type) . " \"{$slug}\" is already installed. Enable “Overwrite existing files” to replace it."
                    : ($this->isActive($type, $slug) ? "The {$type} \"{$slug}\" is currently active. Deactivate it before overwriting." : null);

                // The active theme renders through its parent chain, and an overwrite does not republish the
                // parent's public assets: its new views would go live against stale assets. Refused exactly like
                // deleting that parent.
                if ($refusal === null && $type === 'theme' && $this->themes->activeDependentsOf($slug) !== []) {
                    $refusal = 'The active theme depends on this theme as its parent. Switch themes before overwriting it.';
                }

                if ($refusal !== null) {
                    $txn->rollback();

                    return InstallResult::failure($type, $refusal, [], $slug);
                }
            }

            // 8. Staged swap: stage the candidate privately, back
            //    up the previous directory + owned asset namespace, promote, then commit. Any failure
            //    before the commit restores the previous unit; nothing is deleted before then.
            try {
                $txn->stage($sourceRoot);
                $txn->promote();

                if ($type === 'plugin') {
                    $assetSource = $this->assetPublisher->sourceFor($txn->livePath(), $slug, $data);
                    if ($assetSource !== null) {
                        $txn->publishAssets($assetSource, $this->assetPublisher->assetBase());
                    }
                }

                $warnings = array_merge($warnings, $txn->commit());
                $this->installCommitted = true;
            } catch (\Throwable $e) {
                report($e);

                if (! $txn->rollback()) {
                    return InstallResult::failure(
                        $type,
                        ucfirst($type) . " \"{$slug}\" could not be installed and the previous version could not be fully restored. "
                            . 'It is preserved in ' . $txn->residueLabel() . ' under the ' . $type . 's directory; see the log.',
                        ['rollback_incomplete'],
                        $slug,
                    );
                }

                return InstallResult::failure(
                    $type,
                    ucfirst($type) . " \"{$slug}\" could not be installed: " . rtrim($this->safeMessage($e->getMessage()), '. ')
                        . '. Nothing was changed; any previous version is still installed.',
                    [],
                    $slug,
                );
            }

            $this->refreshDiscovery();

            if ($decision->overridden) {
                $this->recordOverride($type, $slug, (string) $data['version'], $decision);
            }

            return InstallResult::ok(
                $type,
                $slug,
                $destination,
                ucfirst($type) . " \"{$slug}\" installed successfully. It is inactive — activate it when ready.",
                $warnings,
            )->withTrust($decision);
        } catch (\TheNguyen\CMS\Security\SecurityInvariantViolation $e) {
            // A refusal stays a refusal (same contract as the up-front check).
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return InstallResult::failure($type, 'Installation failed: ' . $this->safeMessage($e->getMessage()));
        } finally {
            // Always clean up the temp directory and the staged package, success or failure.
            // An extraction that throws leaves the archive open; Windows cannot unlink an open file.
            $zip = null;
            File::deleteDirectory($tempDir);
            @chmod($stagedZip, 0600); // Windows cannot unlink a read-only file
            @unlink($stagedZip);
        }
    }

    // ---------------------------------------------------------------------
    // ZIP file + entry validation
    // ---------------------------------------------------------------------

    private function trustFailure(string $type, ManualInstallDecision $decision): InstallResult
    {
        return InstallResult::failure(
            $type,
            $decision->message(),
            ['package_trust_' . $decision->outcome->value, $decision->reason],
            $decision->result?->identity?->slug ?? $decision->declared?->slug,
        )->withTrust($decision);
    }

    /**
     * An explicit, per-attempt Super Admin override of an UNSIGNED / UNKNOWN_SIGNER package, recorded with
     * the existing application log (no secrets, no paths). This is NOT a durable audit trail — durable
     * override audit requires D-0a. The override never enrols the signer and persists no trust.
     */
    private function recordOverride(string $type, string $slug, string $version, ManualInstallDecision $decision): void
    {
        try {
            Log::warning('TN CMS package trust override: unsigned/unknown-signer package installed.', [
                'actor_id' => auth()->id(),
                'type' => $type,
                'slug' => $slug,
                'version' => $version,
                'sha256' => $decision->sha256(),
                'classification' => $decision->result?->classification->value,
                'reason' => $decision->result?->reason,
                'mode' => $decision->mode->value,
                'outcome' => 'installed',
                'at' => gmdate('Y-m-d\\TH:i:s\\Z'),
            ]);
        } catch (\Throwable) {
            // Logging must never undo a completed install.
        }
    }

    private function validateZipFile(string $zipPath): ?string
    {
        if (! is_file($zipPath) || ! is_readable($zipPath)) {
            return 'The uploaded file could not be read.';
        }

        if (strtolower((string) pathinfo($zipPath, PATHINFO_EXTENSION)) !== 'zip') {
            return 'Only .zip archives are accepted.';
        }

        return null;
    }

    /**
     * Validate every entry name for path traversal, absolute paths, drive
     * letters, empty/dangerous names, and the entry-count/size limits — BEFORE
     * any extraction happens. Returns the first error, or null when safe.
     */
    private function validateZipEntries(ZipArchive $zip): ?string
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            return 'The archive contains too many files.';
        }

        $totalBytes = 0;
        $seen = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                return 'The archive contains an unreadable entry.';
            }

            $name = (string) $stat['name'];

            if (trim($name) === '') {
                return 'The archive contains an empty entry name.';
            }

            // Normalise Windows separators for a single consistent check.
            $normalized = str_replace('\\', '/', $name);

            // Absolute (unix) or drive-letter (windows) paths are rejected.
            if (str_starts_with($normalized, '/') || preg_match('#^[a-zA-Z]:#', $normalized) === 1) {
                return 'The archive contains an absolute path, which is not allowed.';
            }

            // Colons (drive letters inside a segment, stream wrappers, NTFS alternate data streams)
            // and NUL bytes are never part of a legitimate extension path.
            if (str_contains($normalized, ':') || str_contains($normalized, "\0")) {
                return 'The archive contains an invalid entry name.';
            }

            // Two entries that differ only by case would overwrite each other on a
            // case-insensitive filesystem (Windows/macOS) — refuse the ambiguity.
            $folded = strtolower(rtrim($normalized, '/'));
            if (isset($seen[$folded])) {
                return 'The archive contains duplicate or case-colliding entries.';
            }
            $seen[$folded] = true;

            // Path traversal in any segment.
            foreach (explode('/', $normalized) as $segment) {
                if ($segment === '..') {
                    return 'The archive contains a path-traversal entry (".."), which is not allowed.';
                }
            }

            $totalBytes += (int) ($stat['size'] ?? 0);

            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                return 'The archive is too large to install.';
            }
        }

        return null;
    }

    /**
     * Walk the extracted tree and report whether any path is a symlink.
     */
    private function containsSymlink(string $dir): bool
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($items as $item) {
            if (is_link($item->getPathname())) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Manifest discovery + validation
    // ---------------------------------------------------------------------

    /**
     * Find every occurrence of the manifest filename in the extracted tree.
     * One match → its directory is the source root (handles both a wrapping
     * folder and a flat archive). Zero → missing; more than one → ambiguous.
     *
     * @return array<int, string> absolute manifest file paths
     */
    private function findManifests(string $dir, string $manifestFile): array
    {
        $found = [];

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isFile() && $item->getFilename() === $manifestFile) {
                $found[] = $item->getPathname();
            }
        }

        return $found;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(string $file): ?array
    {
        $data = json_decode((string) File::get($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Required manifest keys missing or empty (name, slug, version, author).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function manifestErrors(array $data): array
    {
        $missing = [];

        foreach (['name', 'slug', 'version', 'author'] as $key) {
            $value = $data[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * Strict slug validation, shared by install (manifest slug → folder name)
     * and delete (caller-supplied slug). The pattern requires a leading
     * lowercase letter or digit, so it inherently rejects an empty slug, a
     * hidden/dot folder (".foo"), whitespace, path separators, "..", drive
     * letters, and uppercase. Reserved names are then refused outright.
     */
    private function validateSlug(string $slug): ?string
    {
        if (! PluginIdentity::isWellFormed($slug)) {
            return "The manifest slug \"{$slug}\" is invalid. Use lowercase letters, numbers, hyphens, or underscores.";
        }

        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            return "The manifest slug \"{$slug}\" is reserved and cannot be used.";
        }

        return null;
    }

    /**
     * Identity rules for a plugin package, checked under the slug lock before anything is written:
     * a new slug is at most 64 characters (an installed longer slug can still be updated), and no other
     * installed plugin may already use the same PHP namespace `Plugins\{Studly}\`.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function pluginIdentityRefusal(string $slug, string $sourceRoot, array $manifest, bool $installed): ?string
    {
        if (! $installed && strlen($slug) > PluginIdentity::MAX_LENGTH) {
            return 'The manifest slug "'.mb_substr($slug, 0, 80).'…" is longer than '.PluginIdentity::MAX_LENGTH.' characters. Use a shorter slug.';
        }

        $this->extensions->flushRegistry();
        $others = $this->extensions->plugins();
        if ($installed) {
            // An update adds no identity: as at activation, only an active twin blocks it (a new twin is still refused against any installed twin).
            $others = array_filter($others, fn ($plugin): bool => $this->extensions->isPluginActiveCommitted($plugin->slug));
        }
        $conflicts = PluginIdentity::phpNamespaceConflicts($slug, PluginIdentity::manifestUsesPhpNamespace($sourceRoot, $manifest), $others);

        return $conflicts === [] ? null : "The plugin \"{$slug}\" uses the PHP namespace ".PluginIdentity::phpNamespace($slug)
            .' of the installed plugin "'.$conflicts[0].'". Two plugins cannot share it.';
    }

    // ---------------------------------------------------------------------
    // Type-specific structure checks
    // ---------------------------------------------------------------------

    /**
     * Themes must ship layouts/master, unless a valid "default" theme exists on
     * disk to inherit missing views from (mirrors ThemeManager view fallback).
     */
    private function themeStructureError(string $sourceRoot): ?string
    {
        $hasMaster = File::exists($sourceRoot . '/views/layouts/master.blade.php');

        if ($hasMaster) {
            return null;
        }

        if ($this->themes->find('default') !== null) {
            return null;
        }

        return 'The theme is missing views/layouts/master.blade.php and no default theme exists to inherit it from.';
    }

    /**
     * Plugins have no extra required files. Declared provider classes are NOT
     * executed or required to exist during install; a missing provider source
     * file is recorded as a non-fatal warning.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>    $warnings  (by-ref) collected non-fatal notes
     */
    private function pluginStructureError(string $sourceRoot, array $data, array &$warnings): ?string
    {
        $providers = is_array($data['providers'] ?? null) ? $data['providers'] : [];

        if ($providers !== [] && ! File::isDirectory($sourceRoot . '/src')) {
            $warnings[] = 'The plugin declares service providers but ships no src/ directory.';
        }

        // Unmet `requires` are reported, not
        // refused: installing never activates, and activation enforces them.
        try {
            $report = app('cms.plugin_dependencies')->checkManifest((string) $data['slug'], $data['requires'] ?? null);

            foreach ($report->messages() as $message) {
                $warnings[] = 'Requirement not met (the plugin cannot be activated until it is): ' . $message . '.';
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Destination + active-state helpers
    // ---------------------------------------------------------------------

    /**
     * Absolute root directory for an extension type.
     *
     * @param  'plugin'|'theme'  $type
     */
    private function typeRoot(string $type): string
    {
        return $type === 'theme'
            ? (string) config('cms.paths.themes', base_path('themes'))
            : (string) config('cms.paths.plugins', base_path('plugins'));
    }

    /**
     * @param  'plugin'|'theme'  $type
     */
    private function destinationPath(string $type, string $slug): string
    {
        return $this->typeRoot($type) . DIRECTORY_SEPARATOR . $slug;
    }

    /**
     * @param  'plugin'|'theme'  $type
     */
    private function isActive(string $type, string $slug): bool
    {
        try {
            return $type === 'theme'
                ? $this->isThemeActiveSafe($slug)
                : $this->isPluginActiveSafe($slug);
        } catch (\Throwable) {
            // If active-state can't be resolved, treat as active (safer: blocks
            // an overwrite/delete rather than risk clobbering a live extension).
            return true;
        }
    }

    /** The committed active state only (TC1); unknown = active (refuse). */
    private function isCommittedActive(string $type, string $slug): bool
    {
        try {
            return $type === 'theme'
                ? $this->themes->committedActiveSlug() === $slug
                : $this->extensions->isPluginActiveCommitted($slug);
        } catch (\Throwable) {
            return true;
        }
    }

    private function isPluginActiveSafe(string $slug): bool
    {
        try {
            // The committed state, read under the extension's operation lock.
            return $this->extensions->isPluginActiveCommitted($slug);
        } catch (\Throwable) {
            return true; // err on the safe side — refuse the destructive action
        }
    }

    /** The stored (committed) or the effective active theme. Unknown = active. */
    private function isThemeActiveSafe(string $slug): bool
    {
        try {
            return $this->themes->committedActiveSlug() === $slug || $this->activeThemeSlugSafe() === $slug;
        } catch (\Throwable) {
            return true;
        }
    }

    private function activeThemeSlugSafe(): ?string
    {
        try {
            // ThemeManager::active() is robust (returns null only when no valid
            // theme exists) and does not throw; the catch is belt-and-braces.
            return $this->themes->active()?->slug;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Best-effort cache clear so freshly installed extensions are discoverable.
     * Discovery itself reads disk per request, so this never blocks the install.
     */
    private function refreshDiscovery(): void
    {
        try {
            settings()->clearCache();
            app('cms.theme')->flushRegistry();
            app('cms.extension')->flushRegistry();
        } catch (\Throwable) {
            // best-effort only
        }
    }

    /**
     * The operator-facing text of an unexpected failure (TD-CORE-034): the failure class only, never the exception
     * message, which can carry SQL statements, paths or other internal detail. The detail goes to the application log.
     */
    private function operatorFailure(string $prefix, \Throwable $e): string
    {
        report($e);

        return $prefix.' ('.class_basename($e).'). The details were written to the application log.';
    }

    /**
     * Strip absolute server paths from a message shown to the user (the full detail is logged).
     */
    private function safeMessage(string $message): string
    {
        $roots = [
            base_path(), storage_path(), sys_get_temp_dir(),
            $this->typeRoot('plugin'), $this->typeRoot('theme'), dirname($this->assetPublisher->destinationFor('x')),
        ];
        foreach ($roots as $root) {
            foreach ([$root, str_replace('\\', '/', $root), str_replace('/', '\\', $root)] as $variant) {
                if ($variant !== '') {
                    $message = str_ireplace($variant, '[path]', $message);
                }
            }
        }

        return $message;
    }

    private function makeTempDir(): string
    {
        $base = storage_path('app' . DIRECTORY_SEPARATOR . 'tncms-installer');

        if (! File::isDirectory($base)) {
            File::makeDirectory($base, 0755, true, true);
        }

        $dir = $base . DIRECTORY_SEPARATOR . Str::random(16);
        File::makeDirectory($dir, 0755, true, true);

        return $dir;
    }
}
