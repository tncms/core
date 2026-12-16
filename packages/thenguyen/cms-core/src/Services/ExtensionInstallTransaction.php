<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Str;
use RuntimeException;
use TheNguyen\CMS\Exceptions\ExtensionInstallBusyException;
use Throwable;

/**
 * One staged, exception-safe install/overwrite of an extension unit
 * (state machine in
 * packages/thenguyen/cms-core/docs/extension-install/ATOMIC-EXTENSION-INSTALL.md).
 *
 * The unit is the live directory `<root>/<slug>` plus, for a plugin declaring public assets, the owned
 * namespace `<assets>/<slug>`. Every swap is a same-volume rename through private, slug-scoped,
 * random transaction directories that sit beside their target (`<root>/.tncms-txn`,
 * `<assets>/.tncms-txn`) and are invisible to discovery (dot-prefixed). Until {@see commit()} the
 * previous unit is kept intact in `…/previous` and is the rollback authority.
 *
 * Exception-safe only: there is no journal, so a killed process leaves the previous copy in
 * `…/previous` for manual recovery (documented), not an automatic restore.
 */
final class ExtensionInstallTransaction
{
    public const TXN_DIR = '.tncms-txn';

    private const STATE_OPEN = 'open';

    private const STATE_COMMITTED = 'committed';

    private const STATE_ROLLED_BACK = 'rolled_back';

    private string $state = self::STATE_OPEN;

    private readonly string $id;

    private readonly string $txnDir;

    /** @var resource|null */
    private $lock = null;

    /** @var array<string, resource> additional locks held until the transaction ends, by lock path */
    private array $extraLocks = [];

    /** Whether this transaction entered the Core-upgrade gate (and must leave it once). */
    private bool $gate = false;

    /** @var resource|null this process's shared hold on the Core-upgrade gate, while the depth is above zero */
    private static $gateHandle = null;

    private static int $gateDepth = 0;

    /** @var resource|null the migration-run lock held by this process */
    private static $migrationHandle = null;

    private static int $migrationDepth = 0;

    /** @var array<string, true> per-extension operation lock files held by this process */
    private static array $heldLocks = [];

    private bool $promoted = false;

    private ?string $assetNamespace = null;

    private ?string $assetTxnDir = null;

    private bool $assetsPromoted = false;

    /**
     * @param  string  $root  the real extension type root (plugins/ or themes/)
     */
    private function __construct(
        private readonly ExtensionInstallFilesystem $fs,
        private readonly string $root,
        private readonly string $slug,
    ) {
        $this->id = strtolower(Str::random(12));
        $this->txnDir = $this->txnRoot().DIRECTORY_SEPARATOR.$this->slug.'.'.$this->id;
    }

    /**
     * Acquire the per-slug lock and open a transaction. Throws when another install of the same slug
     * holds the lock or the Core-owned transaction root is not a plain contained directory.
     */
    public static function begin(ExtensionInstallFilesystem $fs, string $root, string $slug): self
    {
        $txn = new self($fs, $root, $slug);
        $txn->acquireLock();

        return $txn;
    }

    public function livePath(): string
    {
        return $this->root.DIRECTORY_SEPARATOR.$this->slug;
    }

    /** Copy the validated candidate into private staging. Nothing live is touched. */
    public function stage(string $candidateRoot): void
    {
        $this->assertOpen();
        $this->ensurePlainDirectory($this->txnRoot(), $this->root);
        $this->ensurePlainDirectory($this->txnDir, $this->txnRoot());
        $this->fs->copyDirectory($candidateRoot, $this->path('candidate'));
    }

    /** Back up the previous live directory (if any) and promote the staged candidate. */
    public function promote(): void
    {
        $this->assertOpen();

        if ($this->fs->exists($this->livePath())) {
            $this->fs->move($this->livePath(), $this->path('previous'));
        }

        $this->fs->move($this->path('candidate'), $this->livePath());
        $this->promoted = true;
    }

    /**
     * Stage the promoted candidate's declared assets, back up the previous owned namespace (if any)
     * and promote the staged copy. `$realSource` comes from {@see PluginAssetPublisher::sourceFor()}
     * resolved against the live (promoted) directory.
     */
    public function publishAssets(string $realSource, string $assetBase): void
    {
        $this->assertOpen();

        $this->assetNamespace = $assetBase.DIRECTORY_SEPARATOR.$this->slug;
        $this->assetTxnDir = $assetBase.DIRECTORY_SEPARATOR.self::TXN_DIR.DIRECTORY_SEPARATOR.$this->slug.'.'.$this->id;
        $this->ensurePlainDirectory($assetBase.DIRECTORY_SEPARATOR.self::TXN_DIR, $assetBase);
        $this->ensurePlainDirectory($this->assetTxnDir, $assetBase.DIRECTORY_SEPARATOR.self::TXN_DIR);

        $this->fs->copyDirectory($realSource, $this->assetPath('candidate'));
        if ($this->countFiles($realSource) !== $this->countFiles($this->assetPath('candidate'))) {
            throw new RuntimeException('Staged asset copy is incomplete.');
        }

        if ($this->fs->exists($this->assetNamespace)) {
            $this->fs->move($this->assetNamespace, $this->assetPath('previous'));
        }

        $this->fs->move($this->assetPath('candidate'), $this->assetNamespace);
        $this->assetsPromoted = true;
    }

    /**
     * The commit point: the candidate unit is live. Removes backups/staging best-effort and returns
     * user-safe warnings for anything left behind (never rolls back a committed install).
     *
     * @return list<string>
     */
    public function commit(): array
    {
        $this->assertOpen();
        $this->state = self::STATE_COMMITTED;

        $warnings = [];
        foreach (array_filter([$this->txnDir, $this->assetTxnDir]) as $dir) {
            try {
                $this->fs->deleteDirectory($dir);
            } catch (Throwable $e) {
                report($e);
                $warnings[] = 'Installed successfully, but a previous-version backup could not be removed: '.$this->residueLabel($dir).'. It is safe to delete.';
            }
        }

        $this->removeEmptyTxnRoots();
        $this->releaseLock();

        return $warnings;
    }

    /**
     * Restore the previous unit (or remove a failed fresh install). Returns true when everything was
     * restored and staging removed; false when a restore step failed — the residue (including the
     * untouched previous copy) is then deliberately kept for recovery.
     */
    public function rollback(): bool
    {
        if ($this->state !== self::STATE_OPEN) {
            return true;
        }
        $this->state = self::STATE_ROLLED_BACK;

        $restored = true;
        if ($this->assetNamespace !== null && $this->assetTxnDir !== null) {
            $restored = $this->restore($this->assetNamespace, $this->assetPath('previous'), $this->assetPath('failed'), $this->assetsPromoted);
        }
        $restored = $this->restore($this->livePath(), $this->path('previous'), $this->path('failed'), $this->promoted) && $restored;

        if ($restored) {
            foreach (array_filter([$this->txnDir, $this->assetTxnDir]) as $dir) {
                try {
                    $this->fs->deleteDirectory($dir);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        $this->removeEmptyTxnRoots();
        $this->releaseLock();

        return $restored;
    }

    /** User-safe identification of a Core-owned residue directory (no absolute path). */
    public function residueLabel(?string $dir = null): string
    {
        $dir ??= $this->txnDir;

        return basename(dirname($dir)).'/'.basename($dir);
    }

    // -----------------------------------------------------------------------------------------------

    /**
     * Put `$backup` back at `$live`. When the transaction placed something at `$live`, move it aside
     * first (and drop it); with no backup, a promoted fresh install is simply removed.
     */
    private function restore(string $live, string $backup, string $failed, bool $promoted): bool
    {
        try {
            if ($this->fs->exists($backup)) {
                if ($this->fs->exists($live)) {
                    $this->fs->move($live, $failed);
                }
                $this->fs->move($backup, $live);

                return true;
            }

            if ($promoted && $this->fs->exists($live)) {
                $this->fs->move($live, $failed);
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Run $operation while holding the per-extension lock
     * that installs and updates already take, so activation, deactivation, deletion and theme
     * switching never overlap an install, update or each other on the same extension. The lock
     * is non-blocking (busy = refused, nothing changed) and is released by the OS if the
     * process dies. Several slugs are locked in sorted order. Callers take it before any
     * database transaction, never inside one.
     *
     * @template T
     *
     * @param  list<string>  $slugs
     * @param  \Closure(): T  $operation
     * @return T
     *
     * @throws ExtensionInstallBusyException
     */
    public static function exclusively(string $root, array $slugs, \Closure $operation): mixed
    {
        $slugs = array_values(array_unique($slugs));
        sort($slugs);
        $held = [];
        $gate = false;

        try {
            self::enterUpgradeGate();
            $gate = true;

            foreach ($slugs as $slug) {
                $path = self::lockPathFor($root, $slug);

                // A nested operation on an extension this process already holds is refused, never
                // waited for (no self-deadlock, whatever the platform's flock semantics for a second handle).
                if (isset(self::$heldLocks[$path])) {
                    throw new ExtensionInstallBusyException("Another operation on \"{$slug}\" is in progress. Try again shortly.");
                }

                $handle = @fopen($path, 'c');

                if ($handle === false) {
                    throw new RuntimeException('The extension operation lock could not be opened.');
                }

                if (! flock($handle, LOCK_EX | LOCK_NB)) {
                    fclose($handle);

                    throw new ExtensionInstallBusyException("Another operation on \"{$slug}\" is in progress. Try again shortly.");
                }

                $held[$path] = $handle;
                self::$heldLocks[$path] = true;
            }

            return $operation();
        } finally {
            foreach (array_reverse($held, true) as $path => $handle) {
                unset(self::$heldLocks[$path]);
                flock($handle, LOCK_UN);
                fclose($handle);
            }

            if ($gate) {
                self::leaveUpgradeGate();
            }
        }
    }

    /** Whether THIS process holds the operation lock of $slug under $root (inside {@see exclusively()}). */
    public static function holds(string $root, string $slug): bool
    {
        return isset(self::$heldLocks[self::lockPathFor($root, $slug)]);
    }

    /**
     * The per-slug lock file. It lives in Core's private storage (never beside the extensions), keyed
     * by the real extension root + slug, so different roots/slugs never share a lock and the lock
     * leaves no residue in plugins/, themes/ or the public asset base.
     */
    public static function lockPathFor(string $root, string $slug): string
    {
        $realRoot = realpath($root);

        return self::lockDir().DIRECTORY_SEPARATOR.substr(hash('sha256', ($realRoot === false ? $root : $realRoot).'
'.$slug), 0, 32).'.lock';
    }

    /**
     * Extension lifecycle and a Core upgrade never overlap on this node: the upgrade
     * rolls the whole database back to a snapshot on failure, which would silently undo a lifecycle
     * change made meanwhile (a deleted plugin listed active again, its audit rows gone). Every lifecycle
     * lock holds this gate shared and is refused while an upgrade holds its lock (backup → commit,
     * recovery or discard); the upgrade proves nothing is in flight with {@see lifecycleIsQuiet()}.
     *
     * Re-entry: an operation nested inside one that already holds the gate in this
     * process (a ZIP install's slug lock under its archive lock) reuses that held shared lock. While it
     * is held no upgrade can pass {@see lifecycleIsQuiet()}, so the upgrade lock seen at that instant is
     * only a backup or apply about to refuse itself; re-checking it would fail the inner step for nothing.
     * The depth is private to this class and counts only handles this process actually holds.
     *
     * @throws ExtensionInstallBusyException
     */
    private static function enterUpgradeGate(): void
    {
        if (self::$gateDepth > 0) {
            self::$gateDepth++;

            return;
        }

        $handle = @fopen(self::upgradeGatePath(), 'c');
        if ($handle === false) {
            throw new RuntimeException('The extension operation lock could not be opened.');
        }

        // Shared first, then the upgrade lock: an upgrade that locks after this check finds the gate held.
        try {
            $upgrading = ! flock($handle, LOCK_SH | LOCK_NB) || self::upgradeUnresolved();
        } catch (Throwable $e) {
            fclose($handle);

            throw $e;
        }

        if ($upgrading) {
            fclose($handle);

            throw new ExtensionInstallBusyException('A Core upgrade is in progress or needs recovery. Extension changes are paused until it is completed, recovered or discarded (see /upgrade).');
        }

        self::$gateHandle = $handle;
        self::$gateDepth = 1;
    }

    /**
     * One database maintenance operation at a
     * time on this node: the operator's migrate*, db:wipe and db:seed commands, a plugin installation (its
     * migrations, seeders and verification) and a demo import or reset (web or CLI). So the same pending
     * plugin migration never runs twice, and no seeder or demo import works on a half-migrated schema.
     * Ordinary content writes do not take it. The Core upgrade's own step is excluded by the upgrade lock.
     * Non-blocking (a second operation is refused, never queued); re-entrant within a process
     * (migrate:fresh calls migrate); released by the OS when the process ends. Single node only (flock).
     *
     * @throws ExtensionInstallBusyException when another process is migrating
     */
    public static function enterMigrationRun(): void
    {
        if (self::$migrationDepth > 0) {
            self::$migrationDepth++;

            return;
        }

        $handle = @fopen(self::lockDir().DIRECTORY_SEPARATOR.'migrations.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('The migration lock could not be opened.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new ExtensionInstallBusyException('Another database maintenance operation (a migration, a seeder, a plugin installation or a demo import/reset) is running. Try again when it has finished.');
        }

        self::$migrationHandle = $handle;
        self::$migrationDepth = 1;
    }

    public static function leaveMigrationRun(): void
    {
        if (self::$migrationDepth === 0 || --self::$migrationDepth > 0) {
            return;
        }

        flock(self::$migrationHandle, LOCK_UN);
        fclose(self::$migrationHandle);
        self::$migrationHandle = null;
    }

    private static function leaveUpgradeGate(): void
    {
        if (self::$gateDepth === 0 || --self::$gateDepth > 0) {
            return;
        }

        flock(self::$gateHandle, LOCK_UN);
        fclose(self::$gateHandle);
        self::$gateHandle = null;
    }

    /**
     * Fail closed while an upgrade holds its reservation OR any attempt still needs
     * recovery (recover() releases the reservation even when the outcome is RECOVERY_REQUIRED).
     */
    private static function upgradeUnresolved(): bool
    {
        $upgrade = app('cms.upgrade');

        return $upgrade->lock()->isLocked() || $upgrade->blockingRecovery() !== null;
    }

    /**
     * Hold the gate shared for the whole run of one database-mutating console command,
     * so an upgrade cannot start while it runs and it cannot start during an upgrade. Pair every successful
     * call with {@see leaveForCommand()}; a nested call reuses this process's held gate.
     *
     * @throws ExtensionInstallBusyException
     */
    public static function enterForCommand(): void
    {
        self::enterUpgradeGate();
    }

    public static function leaveForCommand(): void
    {
        self::leaveUpgradeGate();
    }

    /**
     * For the upgrade engine, once it holds its lock: true when no extension lifecycle operation is in
     * flight on this node (none can start afterwards while the upgrade lock exists).
     *
     * $siteRoot locates the gate only when no Laravel application is booted (the engine on a bare tree);
     * a booted site always uses its own storage path, the one every lifecycle operation locks.
     */
    public static function lifecycleIsQuiet(?string $siteRoot = null): bool
    {
        $bare = ! (\function_exists('app') && app() instanceof \Illuminate\Contracts\Foundation\Application);
        if ($siteRoot === null || ! $bare) {
            $path = self::upgradeGatePath();
        } else {
            $dir = rtrim(str_replace('\\', '/', $siteRoot), '/').'/storage/app/tncms-installer-locks';
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $path = $dir.'/core-upgrade.gate';
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }

        $quiet = flock($handle, LOCK_EX | LOCK_NB);
        if ($quiet) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $quiet;
    }

    private static function lockDir(): string
    {
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.'tncms-installer-locks');
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir;
    }

    private static function upgradeGatePath(): string
    {
        return self::lockDir().DIRECTORY_SEPARATOR.'core-upgrade.gate';
    }

    private function acquireLock(): void
    {
        self::enterUpgradeGate();

        $handle = @fopen(self::lockPathFor($this->root, $this->slug), 'c');
        if ($handle === false) {
            self::leaveUpgradeGate();

            throw new RuntimeException('The extension install lock could not be opened.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            self::leaveUpgradeGate();

            throw new ExtensionInstallBusyException("Another installation of \"{$this->slug}\" is already in progress. Try again shortly.");
        }

        $this->lock = $handle;
        $this->gate = true;
    }

    /**
     * Also hold the operation lock `$name` (e.g. a PHP-namespace lock shared by twins) until this transaction
     * commits or rolls back. Throws, holding nothing more, when another operation has it.
     */
    public function lockAlso(string $name): void
    {
        $this->assertOpen();
        $path = self::lockPathFor($this->root, $name);

        if (isset($this->extraLocks[$path])) {
            return;
        }

        $handle = isset(self::$heldLocks[$path]) ? false : @fopen($path, 'c');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new ExtensionInstallBusyException('Another operation on a plugin with the same PHP namespace is in progress. Try again shortly.');
        }

        $this->extraLocks[$path] = $handle;
        self::$heldLocks[$path] = true;
    }

    private function releaseLock(): void
    {
        foreach ($this->extraLocks as $path => $handle) {
            unset(self::$heldLocks[$path]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->extraLocks = [];

        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }

        if ($this->gate) {
            $this->gate = false;
            self::leaveUpgradeGate();
        }
    }

    /**
     * Create `$dir` (if absent) and fail closed unless it is a real, non-link directory strictly inside
     * `$parent` — cleanup must never follow a planted link out of the Core-owned roots.
     */
    private function ensurePlainDirectory(string $dir, string $parent): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException('The extension transaction directory could not be created.');
        }

        $realDir = realpath($dir);
        $realParent = realpath($parent);
        if (is_link($dir) || $realDir === false || $realParent === false
            || ! str_starts_with($realDir, $realParent.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('The extension transaction directory is not a contained plain directory.');
        }
    }

    /**
     * Drop the shared `.tncms-txn` roots when nothing (no other transaction, no kept residue) is in
     * them. `rmdir()` refuses a non-empty directory, so a concurrent transaction of another slug is
     * never affected.
     */
    private function removeEmptyTxnRoots(): void
    {
        foreach (array_filter([$this->txnRoot(), $this->assetTxnDir !== null ? dirname($this->assetTxnDir) : null]) as $dir) {
            if (is_dir($dir) && ! is_link($dir)) {
                @rmdir($dir);
            }
        }
    }

    private function assertOpen(): void
    {
        if ($this->state !== self::STATE_OPEN) {
            throw new RuntimeException('The extension install transaction is already closed.');
        }
    }

    private function txnRoot(): string
    {
        return $this->root.DIRECTORY_SEPARATOR.self::TXN_DIR;
    }

    private function path(string $name): string
    {
        return $this->txnDir.DIRECTORY_SEPARATOR.$name;
    }

    private function assetPath(string $name): string
    {
        return (string) $this->assetTxnDir.DIRECTORY_SEPARATOR.$name;
    }

    private function countFiles(string $dir): int
    {
        $count = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $count++;
            }
        }

        return $count;
    }

    public function __destruct()
    {
        // A transaction abandoned by an unexpected throw must not keep the slug locked.
        $this->releaseLock();
    }
}
