<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P09 G3 WP-B-R3 (P09-NEW-002), second part. A bounded connect timeout alone still left a request
 * holding its php-fpm worker for 96 s during an outage (WP-B-R1 recertification): session, cache,
 * settings and error handling each opened the connection again, every time paying the timeout (and
 * Laravel's one retry). After a connect to a database fails, later connects to the same database
 * from the same worker must fail at once for a short cooldown, then try again.
 *
 * 192.0.2.1 is TEST-NET-1 (RFC 5737); see ConnectTimeoutTest for why it reproduces an unreachable host.
 */
final class ConnectFailFastTest extends TestCase
{
    private function probe(string $driver): array
    {
        $name = "failfast_$driver";
        config(["database.connections.$name" => array_merge(config("database.connections.$driver"), [
            // One port per driver: both build the same "mysql:" DSN, which is the memo key.
            'host' => '192.0.2.1', 'port' => $driver === 'mysql' ? '3306' : '3307', 'database' => 'x', 'username' => 'x', 'password' => 'x', 'url' => null, 'unix_socket' => '',
        ])]);
        $started = microtime(true);
        $error = null;
        try {
            DB::connection($name)->getPdo();
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            DB::purge($name);
        }
        $this->assertNotNull($error, 'connected to TEST-NET-1');

        return [microtime(true) - $started, $error];
    }

    public function test_after_a_failed_connect_the_same_worker_fails_at_once_then_retries_after_the_cooldown(): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql not available');
        }

        foreach (['mysql', 'mariadb'] as $driver) {
            [$first, $e] = $this->probe($driver);
            if ($first < 1.0) {
                $this->markTestSkipped("this network rejects TEST-NET-1 at once ({$e->getCode()})");
            }

            // A second, third ... connect in the cooldown (session, cache, settings, error page in the same
            // request) does not wait again.
            foreach ([1, 2, 3] as $n) {
                [$again, $err] = $this->probe($driver);
                $this->assertLessThan(0.5, $again, sprintf('%s: connect #%d after a failure waited %.1f s', $driver, $n + 1, $again));
                $this->assertInstanceOf(\PDOException::class, $err instanceof \PDOException ? $err : $err->getPrevious(), 'the same kind of error is reported');
                $this->assertStringNotContainsString("'x'", $err->getMessage(), 'no credentials in the error');
            }

            // After the cooldown the database is tried again (an outage is not remembered for ever).
            $this->travel(61)->seconds();
            [$later] = $this->probe($driver);
            $this->assertGreaterThan(1.0, $later, "$driver: after the cooldown the connect is attempted again");
            $this->travelBack();
        }
    }

    /** Nothing is remembered across requests: a new application instance starts with an empty memo. */
    public function test_a_failure_is_remembered_only_for_the_current_application_instance(): void
    {
        $memo = app(\TheNguyen\CMS\Support\Database\ConnectFailureMemo::class);
        $memo->remember('k', new \PDOException('down'), PHP_INT_MAX);
        $this->assertSame($memo, app(\TheNguyen\CMS\Support\Database\ConnectFailureMemo::class), 'one memo per application instance');

        $this->refreshApplication();

        $this->assertNull(app(\TheNguyen\CMS\Support\Database\ConnectFailureMemo::class)->active('k', 0.0));
    }

    /**
     * Unreachable or unresolvable (refused, timed out, name lookup failed): the connect is not retried at
     * once, since it fails the same way and only doubles the wait (in Docker a vanished service name took
     * 8 s per lookup). A genuinely lost connection still gets Laravel's one retry.
     */
    public function test_an_unreachable_or_unresolvable_host_is_not_retried_at_once(): void
    {
        $connector = app('db.connector.mysql');
        $retry = new \ReflectionMethod($connector, 'tryAgainIfCausedByLostConnection');
        foreach ([
            'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db failed: Name does not resolve',
            'SQLSTATE[HY000] [2002] Connection timed out',
            'SQLSTATE[HY000] [2002] Connection refused',
            'SQLSTATE[HY000] [2002] No route to host',
            'SQLSTATE[HY000] [2002] A connection attempt failed because the connected party did not properly respond after a period of time',
        ] as $message) {
            $e = new \PDOException($message);
            try {
                $retry->invoke($connector, $e, 'mysql:host=192.0.2.1;port=3399;dbname=x', 'x', 'x', []);
                $this->fail('a second attempt was made for: '.$message);
            } catch (\PDOException $thrown) {
                $this->assertSame($e, $thrown, 'rethrown without a second attempt: '.$message);
            }
        }
    }

    public function test_the_mysql_and_mariadb_connectors_are_the_fail_fast_ones(): void
    {
        $this->assertInstanceOf(\Illuminate\Database\Connectors\MySqlConnector::class, app('db.connector.mysql'));
        $this->assertInstanceOf(\Illuminate\Database\Connectors\MariaDbConnector::class, app('db.connector.mariadb'));
        $this->assertTrue(method_exists(app('db.connector.mysql'), 'failingUntil'), 'mysql connector remembers a failed connect');
        $this->assertTrue(method_exists(app('db.connector.mariadb'), 'failingUntil'), 'mariadb connector remembers a failed connect');
    }
}
