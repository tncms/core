<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

/**
 * Whether this process is a recovery context (Fault Isolation §7.1/§7.2), decided ONCE at
 * bootstrap, before any extension code, from:
 *
 *  - HTTP: the F-root trigger file at a fixed project-root path (outside every filesystem
 *    disk root, public/, storage/, bootstrap/cache, plugins/, themes/). The trigger is an
 *    availability switch only: it carries no secret and no authority (AR-1 §3); HTTP
 *    recovery authority needs a recovery code + the issuer's password.
 *  - CLI (option H): the process environment `TNCMS_RECOVERY=1`, honoured only under the
 *    console SAPI (never config()/env() caches or HTTP input), or the trigger file.
 *
 * Never from `.env`, a web toggle, header, query, cookie or signed URL (G, forbidden).
 * A recovery context computes E = ∅, runs no theme PHP, registers no `theme::`, uses no
 * route/config-derived extension state and renders only Core self-contained views.
 */
final class RecoveryContext
{
    public const TRIGGER_FILE = '.tncms-recovery';

    public const CLI_ENV = 'TNCMS_RECOVERY';

    public const ROUTE_PREFIX = 'tncms-recovery';

    public const HTTP = 'http';

    public const CLI = 'cli';

    private static ?string $mode = null;

    private static bool $decided = false;

    private static ?string $forced = null;

    /** Decide the mode for this process. Idempotent: the first decision stands. */
    public static function decide(string $basePath): ?string
    {
        if (self::$decided) {
            return self::$mode;
        }

        self::$decided = true;

        if (self::$forced !== null) {
            return self::$mode = self::$forced === 'none' ? null : self::$forced;
        }

        $cli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
        $trigger = is_file(self::triggerPathFor($basePath));

        if ($cli) {
            return self::$mode = (getenv(self::CLI_ENV) === '1' || $trigger) ? self::CLI : null;
        }

        return self::$mode = $trigger ? self::HTTP : null;
    }

    public static function active(): bool
    {
        return self::$mode !== null;
    }

    public static function isHttp(): bool
    {
        return self::$mode === self::HTTP;
    }

    public static function isCli(): bool
    {
        return self::$mode === self::CLI;
    }

    public static function triggerPathFor(string $basePath): string
    {
        return rtrim($basePath, '\\/').DIRECTORY_SEPARATOR.self::TRIGGER_FILE;
    }

    public static function triggerPath(): string
    {
        return self::triggerPathFor(base_path());
    }

    public static function triggerPresent(): bool
    {
        return is_file(self::triggerPath());
    }

    /**
     * The recovery-instance fingerprint, read NOW (never cached): SHA-256 of the trigger's content
     * and size AND its file identity (device, inode, creation/change and modification time).
     * Deleting the trigger and re-creating it, even with the same bytes, is a new instance, so a
     * session (or a copied cookie) of an earlier instance never revives (AR-1 §7 (2); review S-2).
     * Null when the trigger is absent: the instance has ended (AR-1 §5).
     */
    public static function instanceFingerprint(): ?string
    {
        $path = self::triggerPath();
        clearstatcache(true, $path);

        if (! is_file($path) || is_link($path)) {
            return null;
        }

        $content = @file_get_contents($path, false, null, 0, 65536);
        $stat = @stat($path);

        if ($content === false || $stat === false) {
            return null;
        }

        return hash('sha256', implode('|', [strlen($content), $stat['dev'], $stat['ino'], $stat['ctime'], $stat['mtime'], $content]));
    }

    /** @internal Tests only. */
    public static function isForcedForTesting(): bool
    {
        return self::$forced !== null;
    }

    /**
     * @internal Tests only: force the mode of the next application boot ('http', 'cli' or 'none';
     *           null restores detection). Production never calls this.
     */
    public static function forceForTesting(?string $mode): void
    {
        self::$forced = $mode;
        self::$decided = false;
        self::$mode = null;
    }
}
