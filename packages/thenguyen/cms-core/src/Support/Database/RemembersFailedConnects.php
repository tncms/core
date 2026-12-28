<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Database;

use Illuminate\Support\Carbon;

/**
 * P09-NEW-002: one database outage costs a request (and the php-fpm worker serving it) one bounded
 * connect, not one per subsystem. After a connect to a DSN fails, further connects to that DSN in the
 * same application instance (one HTTP request, one console command, one test) fail at once with the
 * same error for a short cooldown, then the database is tried again. Keyed by a hash of the DSN
 * (host, port, socket, database; never credentials). Nothing is shared between requests or persisted,
 * and a successful connect clears the entry.
 */
trait RemembersFailedConnects
{
    /** Seconds a failed connect is remembered: short, so a recovered database is used again quickly. */
    public static function cooldownSeconds(): int
    {
        return 10;
    }

    /** @param  array<int, mixed>  $options */
    public function createConnection($dsn, array $config, array $options)
    {
        $memo = app(ConnectFailureMemo::class);
        $key = hash('sha256', (string) $dsn);

        if (($error = $memo->active($key, self::now())) !== null) {
            throw $error;
        }

        try {
            $pdo = parent::createConnection($dsn, $config, $options);
        } catch (\PDOException $e) {
            $memo->remember($key, $e, self::now() + self::cooldownSeconds());

            throw $e;
        }

        $memo->forget($key);

        return $pdo;
    }

    /**
     * Laravel retries a failed connect once when the error looks like a lost connection. A host that is
     * unreachable or unresolvable fails the same way a moment later, so that retry only doubles the wait
     * (P09-NEW-002); any other lost-connection error keeps it.
     *
     * @param  array<int, mixed>  $options
     */
    protected function tryAgainIfCausedByLostConnection(\Throwable $e, $dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        if (preg_match('/\[2002\].*(getaddrinfo|name (or service not known|does not resolve)|timed out|did not properly respond|no route to host|connection refused|actively refused)/i', $e->getMessage()) === 1) {
            throw $e;
        }

        return parent::tryAgainIfCausedByLostConnection($e, $dsn, $username, $password, $options);
    }

    /** Unix time (float) until which connects to $dsn fail at once, or null. */
    public function failingUntil(string $dsn): ?float
    {
        return app(ConnectFailureMemo::class)->until(hash('sha256', $dsn), self::now());
    }

    private static function now(): float
    {
        return Carbon::now()->getPreciseTimestamp(3) / 1000;
    }
}
