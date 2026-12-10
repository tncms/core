<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A protected mutation transaction serialized on a named
 * lock row.
 *
 * The FIRST statement of the transaction updates `cms_security_locks.<name>`:
 *  - MySQL / MariaDB (InnoDB): the UPDATE takes an exclusive row lock that is held
 *    to commit, so concurrent protected transactions on the same lock wait and then
 *    re-read committed data.
 *  - SQLite: the UPDATE acquires the database write lock before any read in the
 *    transaction. This is equivalent to `BEGIN IMMEDIATE` (which Laravel only
 *    issues on PHP >= 8.4 and only through a global connection setting) without
 *    changing global transaction behavior. Lock contention surfaces as
 *    SQLITE_BUSY, which is retried.
 *
 * Laravel's transaction counter and savepoints are used unchanged
 * ({@see ConnectionInterface::transaction()}). When called inside an outer
 * transaction the lock is taken inside that transaction (savepoint) and no retry is
 * attempted: the outer owner decides. A missing lock row fails closed.
 *
 * The callback re-checks its invariants AFTER the lock is held; a count taken
 * before {@see run()} is never sufficient.
 */
final class SerializedTransaction
{
    public const PRIVILEGED_IDENTITY = 'privileged-identity';

    /** The extension state lists (active plugins, errors, sync). */
    public const EXTENSION_STATE = 'extension-state';

    /** Total attempts for a top-level transaction that hits lock contention. */
    public const MAX_ATTEMPTS = 8;

    /** Base back-off in microseconds (doubled per attempt, with jitter). */
    private const BASE_BACKOFF_US = 25_000;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $lock, Closure $callback, ?ConnectionInterface $connection = null): mixed
    {
        $connection ??= DB::connection();
        $topLevel = $connection->transactionLevel() === 0;
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $connection->transaction(static function () use ($connection, $lock, $callback): mixed {
                    self::acquire($connection, $lock);

                    return $callback();
                });
            } catch (Throwable $e) {
                if (! $topLevel || $attempt >= self::MAX_ATTEMPTS || ! self::isContention($e)) {
                    throw $e;
                }

                usleep(self::BASE_BACKOFF_US * (2 ** min($attempt - 1, 5)) + random_int(0, self::BASE_BACKOFF_US));
            }
        }
    }

    /**
     * Take the lock inside a transaction the caller already opened (for authorities
     * that manage their own transaction, e.g. the user deletion manager). On SQLite
     * call it before the transaction's first read where possible.
     */
    public static function lockWithin(string $lock, ?ConnectionInterface $connection = null): void
    {
        $connection ??= DB::connection();

        if ($connection->transactionLevel() < 1) {
            throw new \LogicException('lockWithin() requires an open transaction.');
        }

        self::acquire($connection, $lock);
    }

    private static function acquire(ConnectionInterface $connection, string $lock): void
    {
        $updated = $connection->table('cms_security_locks')
            ->where('name', $lock)
            ->update([
                'version' => $connection->raw('version + 1'),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new SerializationUnavailableException(
                sprintf('The security lock "%s" is missing; protected mutations are refused until it is restored (php artisan migrate or cms:security:recover).', $lock)
            );
        }
    }

    /**
     * Lock contention that is safe to retry from the start of the transaction:
     * SQLite SQLITE_BUSY / SQLITE_LOCKED, MySQL/MariaDB deadlock (1213), lock
     * wait timeout (1205) or MariaDB snapshot-isolation conflict (1020).
     */
    public static function isContention(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $message = strtolower($current->getMessage());

            if (str_contains($message, 'database is locked') || str_contains($message, 'database table is locked') || str_contains($message, 'sqlite_busy')) {
                return true;
            }

            if ($current instanceof QueryException || $current instanceof \PDOException) {
                $info = $current instanceof \PDOException ? $current->errorInfo : ($current->errorInfo ?? null);
                $driverCode = is_array($info) ? (int) ($info[1] ?? 0) : 0;

                // 1020: MariaDB >= 11.8 snapshot isolation ("Record has changed since last
                // read"): a row read after the lock was changed by a committed
                // non-serialized writer; the whole transaction is safe to restart
                // (shown by a concurrency probe).
                if (in_array($driverCode, [5, 6, 1020, 1205, 1213], true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
