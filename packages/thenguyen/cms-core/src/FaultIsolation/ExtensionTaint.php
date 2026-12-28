<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Process taint (Fault Isolation contract §3.1). Once extension code started
 * executing in a process, any Throwable escaping it during register, routes,
 * boot, the activation probe or a lifecycle hook marks the process tainted. A
 * tainted process never dispatches: HTTP answers the Core self-contained 503,
 * the console exits non-zero. It is never rescued; recovery is a new process.
 *
 * Process-local by design: nothing is persisted from the request path.
 */
final class ExtensionTaint
{
    private static ?array $failure = null;

    /** Seconds between two boot-failure log records for the same source and class. */
    private const LOG_WINDOW = 60;

    public static function mark(string $source, string $stage, Throwable $e): void
    {
        self::$failure ??= ['source' => $source, 'stage' => $stage, 'class' => $e::class];
        self::log($source, $stage, $e::class);
    }

    /** @var list<array{source: string, stage: string}> extension stages running right now, innermost last */
    private static array $frames = [];

    /**
     * Core is about to run extension code for $source at $stage. Pair with {@see leave()} in a `finally`, so a PHP
     * fatal that no `catch` can see is still attributed to the extension ({@see ExtensionFatal}).
     */
    public static function enter(string $source, string $stage): void
    {
        self::$frames[] = ['source' => $source, 'stage' => $stage];
    }

    public static function leave(): void
    {
        array_pop(self::$frames);
    }

    /** @return array{source: string, stage: string}|null the innermost running extension stage */
    public static function running(): ?array
    {
        return self::$frames === [] ? null : self::$frames[array_key_last(self::$frames)];
    }

    public static function isTainted(): bool
    {
        return self::$failure !== null;
    }

    /** @return array{source: string, stage: string, class: string}|null */
    public static function failure(): ?array
    {
        return self::$failure;
    }

    /**
     * @internal Test isolation only: PHPUnit runs many applications in one PHP process.
     */
    public static function resetForTesting(): void
    {
        self::$failure = null;
        self::$frames = [];
    }

    /** Rate-limited boot-failure record: exception class and source only, never the message. */
    private static function log(string $source, string $stage, string $class): void
    {
        try {
            if (! Cache::add('tncms:fi:bootfail:'.sha1($source.'|'.$stage.'|'.$class), 1, self::LOG_WINDOW)) {
                return;
            }
        } catch (Throwable) {
            // No cache: log anyway (a log line is not state).
        }

        try {
            Log::error('TN CMS: extension bootstrap failed; this process is tainted and serves no request.', [
                'source' => mb_substr($source, 0, 80),
                'stage' => $stage,
                'exception' => $class,
            ]);
        } catch (Throwable) {
            // Logging must never turn a taint into something else.
        }
    }
}
