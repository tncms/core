<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * P09 G3 WP-B-R3 (P09-NEW-002): with the database host unreachable (packets dropped, e.g. a stopped
 * container or a firewalled host), every request waited the PHP default socket timeout (60 s) per
 * connection attempt before its correct 503 (64-192 s measured in WP-B B3), holding a php-fpm
 * worker the whole time. The MySQL and MariaDB connections must use a short, bounded connect timeout.
 *
 * 192.0.2.1 is TEST-NET-1 (RFC 5737): never routed, so on most hosts a connect to it is silently
 * dropped, exactly the unreachable case. Where the network rejects it at once instead, the
 * behavioural check is skipped (it would prove nothing) and only the configuration is asserted.
 */
final class ConnectTimeoutTest extends TestCase
{
    public function test_mysql_and_mariadb_connections_have_a_bounded_connect_timeout(): void
    {
        foreach (['mysql', 'mariadb'] as $name) {
            $options = config("database.connections.$name.options");
            $this->assertIsArray($options);
            $this->assertArrayHasKey(PDO::ATTR_TIMEOUT, $options, "$name has no connect timeout");
            $this->assertGreaterThanOrEqual(1, $options[PDO::ATTR_TIMEOUT]);
            $this->assertLessThanOrEqual(30, $options[PDO::ATTR_TIMEOUT]);
        }
    }

    public function test_an_unreachable_database_host_fails_within_the_bound(): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql not available');
        }

        foreach (['mysql', 'mariadb'] as $name) {
            config(["database.connections.probe_$name" => array_merge(config("database.connections.$name"), [
                // One port per driver: both build the same "mysql:" DSN, and a failed connect is remembered per DSN.
                'host' => '192.0.2.1', 'port' => $name === 'mysql' ? '3306' : '3307', 'database' => 'x', 'username' => 'x', 'password' => 'x',
                'url' => null, 'unix_socket' => '',
            ])]);
            $started = microtime(true);
            try {
                DB::connection("probe_$name")->getPdo();
                $this->fail('connected to TEST-NET-1');
            } catch (\PDOException $e) {
                $elapsed = microtime(true) - $started;
            } finally {
                DB::purge("probe_$name");
            }

            if ($elapsed < 1.0) {
                $this->markTestSkipped("this network rejects TEST-NET-1 at once ({$e->getCode()}); the unreachable case cannot be reproduced here");
            }
            // One attempt: an unreachable or unresolvable host is not retried at once (it fails the same way).
            $bound = (int) (config("database.connections.$name.options")[PDO::ATTR_TIMEOUT] ?? 5) + 3;
            $this->assertLessThan($bound, $elapsed, sprintf('%s: unreachable host took %.1f s', $name, $elapsed));
            $this->assertStringNotContainsString('password', strtolower($e->getMessage()));
        }
    }
}
