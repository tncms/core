<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Upgrade;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
use ZipArchive;

/**
 * Early, read-only evaluation of the security identity cutover BEFORE maintenance.
 *
 * The cutover migration stays the authority: it revalidates the approval and fails closed. This
 * check only moves the same decision before the backup and maintenance steps, so an operator sees
 * "approval required" with the fingerprint instead of a rollback.
 *
 * Engine-local on purpose: the package CLI bridge loads `src/Upgrade/*` from the target package onto
 * an OLD site that has no identity classes. Those classes are then taken from the package itself,
 * each file verified against the package ownership record, exactly as the standalone preflight tool
 * does. It never writes an approval, never changes a role and never sends mail. E-mail verification
 * is reported for information only and is never a condition.
 */
final class IdentityCutoverReadiness
{
    public const MIGRATION = '2026_12_01_000004_security_identity_cutover';

    public const NOT_REQUIRED = 'not_required';

    public const READY = 'ready';

    public const APPROVAL_REQUIRED = 'approval_required';

    public const APPROVAL_STALE = 'approval_stale';

    public const BLOCKED = 'blocked';

    public const UNKNOWN = 'unknown';

    private const MIGRATION_FILE = 'packages/thenguyen/cms-core/database/migrations/'.self::MIGRATION.'.php';

    private const IDENTITY_DIR = 'packages/thenguyen/cms-core/src/Security/Identity/';

    /** Load order: each file only depends on the ones before it. */
    private const IDENTITY_CLASSES = ['CanonicalEmail', 'SecurityUpgradeBlocked', 'IdentityCutoverGate', 'PrivilegedIdentityPreflight'];

    private const NS = 'TheNguyen\\CMS\\Security\\Identity\\';

    /** @var array<class-string, string> classes this process defined from verified package bytes (=> sha256) */
    private static array $loaded = [];

    /**
     * @param  array<string, mixed>  $ownedFiles  the package's verified ownership record "files" (rel => sha256)
     * @param  callable(): bool|null  $migrationApplied  overridable for tests; defaults to the site's migrations table
     * @return array{state: string, ok: bool, detail: string, fingerprint: ?string, blocking: list<string>, holders: int, unverified: int}
     */
    public static function evaluate(string $zipPath, array $ownedFiles, ?callable $migrationApplied = null): array
    {
        if (! self::carriesCutover($ownedFiles)) {
            return self::result(self::NOT_REQUIRED, 'this package carries no security identity cutover');
        }

        try {
            if (($migrationApplied ?? self::migrationApplied(...))()) {
                return self::result(self::NOT_REQUIRED, 'the security identity cutover is already applied on this site');
            }

            if (($problem = self::loadIdentityClasses($zipPath, $ownedFiles)) !== null) {
                return self::result(self::UNKNOWN, $problem.'; the upgrade is refused before any change');
            }

            $preflight = self::NS.'PrivilegedIdentityPreflight';
            $gate = self::NS.'IdentityCutoverGate';
            $report = (new $preflight)->run();
        } catch (Throwable) {
            return self::result(self::UNKNOWN, 'the privileged identity state could not be evaluated; the upgrade is refused before any change');
        }

        $holders = \count($report['role_holders']);
        $unverified = \count(array_filter($report['role_holders'], static fn (array $r): bool => ! $r['verified']));
        $fp = (string) $report['fingerprint'];
        // Verification state is part of the reviewed identity state (fingerprint, unchanged since 1.0.0-beta.7.1.42.1):
        // verifying AFTER approving makes the approval stale, so the order is stated.
        $info = $holders > 0 ? sprintf(' E-mail verification (information only, not required): %d of %d Super Administrator(s) unverified; '
            .'anyone who wants to verify should do it before the approval, because verifying afterwards requires approving the new fingerprint.', $unverified, $holders) : '';

        if ($report['fresh']) {
            return self::result(self::READY, 'fresh installation: no approval needed', $fp);
        }

        if ($report['blocking'] !== []) {
            return self::result(self::BLOCKED, sprintf('security identity cutover blocked (%s) (fingerprint %s); resolve the blockers listed by `php artisan cms:security:preflight` first.%s',
                implode(', ', $report['blocking']), $fp, $info), $fp, $report['blocking'], $holders, $unverified);
        }

        $approval = $gate::approvalValue();

        if ($approval === null) {
            return self::result(self::APPROVAL_REQUIRED, sprintf('operator approval required (fingerprint %s). Review the Super Administrator accounts, then approve: write the fingerprint to storage/%s or run `php artisan cms:security:approve-identities %s` (on the old release: tools/security/tncms-security-preflight.php from the package). Nothing has been changed.%s',
                $fp, $gate::APPROVAL_FILE, $fp, $info), $fp, ['operator_approval_required'], $holders, $unverified);
        }

        if (! hash_equals($fp, $approval)) {
            return self::result(self::APPROVAL_STALE, sprintf('the stored approval does not match the current privileged identity state (fingerprint now %s). Review again and approve the current fingerprint. Nothing has been changed.%s',
                $fp, $info), $fp, ['operator_approval_stale_or_mismatched'], $holders, $unverified);
        }

        return self::result(self::READY, 'operator approval matches the current privileged identity state.'.$info, $fp, [], $holders, $unverified);
    }

    /**
     * Super Administrator e-mail verification on the INSTALLED site, read directly (any release).
     *
     * @return array{holders: int, unverified: int}|null null when it cannot be read
     */
    public static function installedVerification(): ?array
    {
        try {
            if (! Schema::hasTable('cms_role_user') || ! Schema::hasTable('cms_roles')) {
                return null;
            }
            $rows = DB::table('cms_role_user')
                ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
                ->join('users', 'users.id', '=', 'cms_role_user.user_id')
                ->where('cms_roles.slug', 'super-admin')
                ->get(['users.email_verified_at']);
        } catch (Throwable) {
            return null;
        }

        return ['holders' => $rows->count(), 'unverified' => $rows->whereNull('email_verified_at')->count()];
    }

    /** @param  array<string, mixed>  $ownedFiles */
    public static function carriesCutover(array $ownedFiles): bool
    {
        return isset($ownedFiles[self::MIGRATION_FILE]);
    }

    /** A directory only the site's own user can write (never the shared system temp directory). */
    public static function privateDir(?string $root = null): ?string
    {
        if ($root === null && ! (\function_exists('app') && app()->bound('path.storage'))) {
            return null;
        }
        $dir = $root !== null ? rtrim($root, '/\\').'/storage/framework/tncms-identity' : storage_path('framework/tncms-identity');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return null;
        }
        @chmod($dir, 0700);

        return $dir;
    }

    private static function migrationApplied(): bool
    {
        return Schema::hasTable('migrations') && DB::table('migrations')->where('migration', self::MIGRATION)->exists();
    }

    /**
     * Define the identity classes from the verified package files unless they are already defined.
     * An already-defined class must be byte-identical to the package's, otherwise this process would
     * compute a different fingerprint than the migration: refuse instead.
     *
     * @param  array<string, mixed>  $ownedFiles
     */
    private static function loadIdentityClasses(string $zipPath, array $ownedFiles): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return 'the package could not be read';
        }

        try {
            foreach (self::IDENTITY_CLASSES as $class) {
                $rel = self::IDENTITY_DIR.$class.'.php';
                $listed = $ownedFiles[$rel] ?? null;
                $source = $zip->getFromName($rel);
                if (! \is_string($listed) || ! \is_string($source) || ! hash_equals($listed, hash('sha256', $source))) {
                    return "the package identity file $class does not match its ownership record";
                }

                $fqcn = self::NS.$class;
                $declared = class_exists($fqcn, false) || interface_exists($fqcn, false);
                if (! $declared) {
                    $site = base_path($rel);
                    // The site's own copy is used only when it is the package's exact file (manual copy of this release).
                    if (is_file($site) && hash_equals($listed, (string) hash_file('sha256', $site))) {
                        require_once $site;
                    } else {
                        $dir = self::privateDir();
                        $tmp = $dir === null ? false : tempnam($dir, 'identity');
                        if ($tmp === false || file_put_contents($tmp, $source) !== \strlen($source)
                            || ! hash_equals($listed, (string) hash_file('sha256', $tmp))) {
                            if ($tmp !== false) {
                                @unlink($tmp);
                            }
                            return 'a temporary file could not be written';
                        }
                        try {
                            require_once $tmp;
                        } finally {
                            @unlink($tmp);
                        }
                    }
                    self::$loaded[$fqcn] = $listed;
                    continue;
                }

                if (isset(self::$loaded[$fqcn])) {
                    if (! hash_equals(self::$loaded[$fqcn], $listed)) {
                        return "the identity class $class was loaded from a different package";
                    }
                    continue;
                }
                $file = (new \ReflectionClass($fqcn))->getFileName();
                if (! \is_string($file) || ! hash_equals($listed, (string) @hash_file('sha256', $file))) {
                    return "this process already loaded a different copy of the identity class $class than the package carries, so the package's "
                        .'decision cannot be computed here; review and approve with the package\'s tools/security/tncms-security-preflight.php '
                        .'(or `php artisan cms:security:preflight` on the site), then run the upgrade again';
                }
            }
        } finally {
            $zip->close();
        }

        return null;
    }

    /**
     * @param  list<string>  $blocking
     * @return array{state: string, ok: bool, detail: string, fingerprint: ?string, blocking: list<string>, holders: int, unverified: int}
     */
    private static function result(string $state, string $detail, ?string $fingerprint = null, array $blocking = [], int $holders = 0, int $unverified = 0): array
    {
        return [
            'state' => $state,
            'ok' => \in_array($state, [self::NOT_REQUIRED, self::READY], true),
            'detail' => $detail,
            'fingerprint' => $fingerprint,
            'blocking' => $blocking,
            'holders' => $holders,
            'unverified' => $unverified,
        ];
    }
}
