<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Throwable;

/**
 * The suite's main database connection may only be SQLite or a MySQL/MariaDB server the run declared disposable
 * ({@see DisposableMySql}): marker schema + owner-token row, and the suite database listed in
 * TNCMS_TEST_MYSQL_ALLOW_SCHEMAS. RefreshDatabase runs migrate:fresh on that connection, so anything else (a site
 * database on the shared development server at 127.0.0.1:3306) is refused before the first test, and before any connection when the
 * configuration alone shows it. See tests/README.md.
 */
final class MainConnectionGuard
{
    public const README = 'tests/README.md, "Database-backed test runs"';

    /**
     * Why the resolved main connection may not be used, decided from configuration alone (no connection).
     *
     * @param  array<string, mixed>  $connection  the default connection as the test application resolves it
     * @param  array<string, string>  $env  usually getenv()
     * @param  list<string>|null  $resolved  host addresses for {@see DisposableMySql::isSharedEndpoint()} (pure tests)
     * @param  list<string>|null  $local  local interface addresses (pure tests)
     */
    public static function problem(array $connection, array $env, ?array $resolved = null, ?array $local = null): ?string
    {
        $driver = strtolower((string) ($connection['driver'] ?? ''));

        if ($driver === 'sqlite') {
            return null;
        }

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return "the main connection driver '{$driver}' is not supported for test runs; use SQLite or a declared disposable MySQL/MariaDB server";
        }

        try {
            $declared = DisposableMySql::configured($env);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        if ($declared === null) {
            return 'the main connection is MySQL/MariaDB but no disposable server is declared: set '.DisposableMySql::MARKER
                .', TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN, TNCMS_TEST_MYSQL_HOST/_PORT/_USER and list the suite database in TNCMS_TEST_MYSQL_ALLOW_SCHEMAS';
        }

        if ((string) ($connection['unix_socket'] ?? '') !== '') {
            return 'the main connection uses a unix socket, which cannot be proven to be the declared disposable server';
        }

        $hosts = $connection['host'] ?? '';
        $hosts = is_array($hosts) ? array_map('strval', $hosts) : [(string) $hosts];
        $port = (string) ($connection['port'] ?? '');

        if (preg_match('/^0*[0-9]{1,5}$/', $port) !== 1) {
            return "the main connection port '{$port}' is not a port number";
        }

        foreach ($hosts as $host) {
            if (DisposableMySql::isSharedEndpoint($host, (int) $port, $resolved, $local)) {
                return "the main connection {$host}:{$port} reaches this host's port 3306, the shared server, never a disposable one";
            }

            if (strtolower($host) !== strtolower($declared['host']) || (int) $port !== (int) $declared['port']) {
                return "the main connection {$host}:{$port} is not the declared disposable server {$declared['host']}:{$declared['port']}";
            }
        }

        $database = (string) ($connection['database'] ?? '');

        if (! in_array($database, $declared['allow'], true)) {
            return "the main connection database '{$database}' is not listed in TNCMS_TEST_MYSQL_ALLOW_SCHEMAS, so the run does not own it";
        }

        return null;
    }

    /**
     * Refuse the run (exit 2, before any test) unless the main connection is allowed. For MySQL/MariaDB the declared
     * server's marker, owner token and schema set are verified with read-only statements.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function enforce(array $connection): void
    {
        $env = getenv();
        $problem = self::problem($connection, $env);

        if ($problem === null && strtolower((string) ($connection['driver'] ?? '')) !== 'sqlite') {
            try {
                DisposableMySql::connect((array) DisposableMySql::configured($env));
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }
        }

        if ($problem !== null) {
            fwrite(STDERR, "Refusing to start: {$problem}. See ".self::README.".\n");
            exit(PhpunitRunLock::REFUSED);
        }
    }
}
