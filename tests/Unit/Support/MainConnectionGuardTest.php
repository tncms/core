<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableMySql;
use Tests\Support\MainConnectionGuard;

/**
 * OD-H2-1: the suite's main connection is SQLite or a declared disposable MySQL/MariaDB server. Pure: no connection
 * and no DNS (addresses are injected), so every refusal is proven to happen from configuration alone.
 */
final class MainConnectionGuardTest extends TestCase
{
    private const TOKEN = 'p03bh2-0123456789abcdef';

    private const ENV = [
        'TNCMS_TEST_MYSQL_DISPOSABLE' => 'tncms_disposable_run1',
        'TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN' => self::TOKEN,
        'TNCMS_TEST_MYSQL_HOST' => 'db',
        'TNCMS_TEST_MYSQL_PORT' => '3306',
        'TNCMS_TEST_MYSQL_USER' => 'root',
        'TNCMS_TEST_MYSQL_ALLOW_SCHEMAS' => 'suite_t',
    ];

    private const MYSQL = ['driver' => 'mysql', 'host' => 'db', 'port' => '3306', 'database' => 'suite_t', 'unix_socket' => ''];

    /** @param array<string, mixed> $c @param array<string, string> $env */
    private static function problem(array $c, array $env = self::ENV, array $resolved = ['172.18.0.2']): ?string
    {
        return MainConnectionGuard::problem($c, $env, $resolved, ['172.18.0.3']);
    }

    public function test_sqlite_is_always_allowed_and_needs_no_declaration(): void
    {
        $this->assertNull(self::problem(['driver' => 'sqlite', 'database' => ':memory:'], []));
        $this->assertNull(self::problem(['driver' => 'sqlite', 'database' => '/tmp/x.sqlite'], []));
    }

    public function test_a_declared_owned_disposable_server_is_allowed_for_mysql_and_mariadb(): void
    {
        $this->assertNull(self::problem(self::MYSQL));
        $this->assertNull(self::problem(['driver' => 'mariadb'] + self::MYSQL));
        $this->assertNull(self::problem(['host' => ['db'], 'port' => 3306] + self::MYSQL), 'read/write host arrays and integer ports');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, string>, 2: string}> */
    public static function refused(): array
    {
        $at = static fn (string $host, string $port = '3306'): array => ['host' => $host, 'port' => $port] + self::MYSQL;
        $declaredAt = static fn (string $host, string $port = '3306'): array => ['TNCMS_TEST_MYSQL_HOST' => $host, 'TNCMS_TEST_MYSQL_PORT' => $port] + self::ENV;

        return [
            'mysql, nothing declared (site .env on the shared server)' => [$at('127.0.0.1'), [], 'no disposable server is declared'],
            'mysql, only a host declared (pre-H2 harness)' => [self::MYSQL, ['TNCMS_TEST_MYSQL_HOST' => 'db'], 'no disposable server is declared'],
            'declared without the owner token' => [self::MYSQL, array_diff_key(self::ENV, ['TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN' => 1]), 'TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN must be set'],
            'pgsql' => [['driver' => 'pgsql'] + self::MYSQL, self::ENV, "driver 'pgsql' is not supported"],
            'sqlsrv' => [['driver' => 'sqlsrv'] + self::MYSQL, self::ENV, "driver 'sqlsrv' is not supported"],
            'unix socket' => [['unix_socket' => '/run/mysqld/mysqld.sock'] + self::MYSQL, self::ENV, 'unix socket'],
            'main connection elsewhere than declared' => [$at('db2'), self::ENV, 'is not the declared disposable server db:3306'],
            'main connection on another port than declared' => [$at('db', '3307'), self::ENV, 'is not the declared disposable server'],
            'one of the read/write hosts elsewhere' => [['host' => ['db', 'site-db']] + self::MYSQL, self::ENV, 'site-db:3306 is not the declared'],
            'suite database not owned' => [['database' => 'laravel_cms'] + self::MYSQL, self::ENV, "'laravel_cms' is not listed in TNCMS_TEST_MYSQL_ALLOW_SCHEMAS"],
            'bad port' => [$at('db', '3306;x'), self::ENV, 'is not a port number'],
            // 3306 loopback spellings, refused even if the run "declared" the same endpoint
            'main 127.0.0.1:3306' => [$at('127.0.0.1'), $declaredAt('192.0.2.1'), 'shared server'],
            'main localhost:03306' => [$at('localhost', '03306'), $declaredAt('192.0.2.1'), 'shared server'],
            'main 127.1:3306' => [$at('127.1'), $declaredAt('192.0.2.1'), 'shared server'],
            'main 0x7f.1:3306' => [$at('0x7f.1'), $declaredAt('192.0.2.1'), 'shared server'],
            'main [::1]:3306' => [$at('[::1]'), $declaredAt('192.0.2.1'), 'shared server'],
            'main host.docker.internal:3306' => [$at('host.docker.internal'), $declaredAt('192.0.2.1'), 'shared server'],
            'declared 127.0.0.1:3306 itself' => [$at('127.0.0.1'), $declaredAt('127.0.0.1'), 'shared server'],
        ];
    }

    /** @param array<string, mixed> $c @param array<string, string> $env */
    #[DataProvider('refused')]
    public function test_any_other_main_connection_is_refused_before_connecting(array $c, array $env, string $reason): void
    {
        $this->assertStringContainsString($reason, (string) self::problem($c, $env));
    }

    public function test_a_name_resolving_to_this_host_on_3306_is_refused(): void
    {
        $this->assertStringContainsString('shared server', (string) MainConnectionGuard::problem(['host' => 'devbox'] + self::MYSQL, ['TNCMS_TEST_MYSQL_HOST' => 'devbox'] + self::ENV, ['127.0.0.1'], []));
        $this->assertStringContainsString('shared server', (string) MainConnectionGuard::problem(['host' => 'lan'] + self::MYSQL, ['TNCMS_TEST_MYSQL_HOST' => 'lan'] + self::ENV, ['192.168.1.20'], ['192.168.1.20']));
    }

    public function test_refusals_tell_the_harness_what_to_create_and_declare(): void
    {
        $this->assertStringContainsString('tncms_disposable_owner', DisposableMySql::HARNESS_HINT);
        $this->assertStringContainsString('TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN', (string) self::problem(self::MYSQL, []));
        $this->assertStringContainsString('tests/README.md', MainConnectionGuard::README);
    }
}
