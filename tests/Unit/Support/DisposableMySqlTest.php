<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\DisposableMySql;

/**
 * The disposable-server guard of the MySQL tests that create and drop schemas. Pure: nothing here connects to any
 * server, so a missing or unsafe configuration is proven to stop before a connection could be opened.
 */
final class DisposableMySqlTest extends TestCase
{
    private const TOKEN = 'p03bh2-0123456789abcdef';

    /** 192.0.2.10 is TEST-NET-1: a literal, never this host, never resolved. */
    private const DECLARED = [
        'TNCMS_TEST_MYSQL_DISPOSABLE' => 'tncms_disposable_run1',
        'TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN' => self::TOKEN,
        'TNCMS_TEST_MYSQL_HOST' => '192.0.2.10',
        'TNCMS_TEST_MYSQL_PORT' => '3306',
        'TNCMS_TEST_MYSQL_USER' => 'root',
    ];

    public function test_without_the_marker_no_server_is_used_whatever_else_is_configured(): void
    {
        $this->assertNull(DisposableMySql::configured([]));
        $this->assertNull(DisposableMySql::configured(['TNCMS_TEST_MYSQL_HOST' => '127.0.0.1', 'TNCMS_TEST_MYSQL_PORT' => '3306', 'TNCMS_TEST_MYSQL_USER' => 'root', 'TNCMS_TEST_MYSQL_PASSWORD' => '']));
        $this->assertNull(DisposableMySql::configured(['TNCMS_TEST_MYSQL_DISPOSABLE' => ''] + self::DECLARED));
        $this->assertNull(DisposableMySql::configured(self::DECLARED, 'TNCMS_TEST_MARIADB'), 'a MySQL declaration does not declare a MariaDB server');
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function refusedDeclarations(): array
    {
        $without = static fn (string $key): array => array_diff_key(self::DECLARED, [$key => true]);
        $at = static fn (string $host, string $port = '3306'): array => ['TNCMS_TEST_MYSQL_HOST' => $host, 'TNCMS_TEST_MYSQL_PORT' => $port] + self::DECLARED;

        return [
            'no host' => [$without('TNCMS_TEST_MYSQL_HOST'), 'TNCMS_TEST_MYSQL_HOST must be set'],
            'no port' => [$without('TNCMS_TEST_MYSQL_PORT'), 'TNCMS_TEST_MYSQL_PORT must be set'],
            'no user' => [$without('TNCMS_TEST_MYSQL_USER'), 'TNCMS_TEST_MYSQL_USER must be set'],
            'no owner token' => [$without('TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN'), 'TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN must be set'],
            'short owner token' => [['TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN' => 'abc'] + self::DECLARED, 'must be 16-128 characters'],
            'empty host' => [['TNCMS_TEST_MYSQL_HOST' => ''] + self::DECLARED, 'TNCMS_TEST_MYSQL_HOST must be set'],
            'host injects a DSN key' => [$at('192.0.2.10;port=3307'), 'must be a host name or address'],
            'port not a number' => [$at('192.0.2.10', '3306;dbname=x'), 'must be a port number'],
            'port 0' => [$at('192.0.2.10', '0'), 'must be a port number'],
            'port out of range' => [$at('192.0.2.10', '70000'), 'must be a port number'],
            'marker is a site database' => [['TNCMS_TEST_MYSQL_DISPOSABLE' => 'laravel_cms'] + self::DECLARED, 'tncms_disposable_* marker'],
            'marker is a system schema' => [['TNCMS_TEST_MYSQL_DISPOSABLE' => 'mysql'] + self::DECLARED, 'tncms_disposable_* marker'],
            'marker without a suffix' => [['TNCMS_TEST_MYSQL_DISPOSABLE' => 'tncms_disposable_'] + self::DECLARED, 'tncms_disposable_* marker'],
            // LOW-A: every spelling of this host's port 3306 is the shared server.
            'local 127.0.0.1:3306' => [$at('127.0.0.1'), 'shared server'],
            'local 127.0.0.1:03306' => [$at('127.0.0.1', '03306'), 'shared server'],
            'local 127.0.0.1:003306' => [$at('127.0.0.1', '003306'), 'shared server'],
            'local 127.1:3306' => [$at('127.1'), 'shared server'],
            'local 127.0.1:03306' => [$at('127.0.1', '03306'), 'shared server'],
            'local 0x7f.1:3306' => [$at('0x7f.1'), 'shared server'],
            'local 0x7f000001:3306' => [$at('0x7f000001'), 'shared server'],
            'local 0177.0.0.1:3306' => [$at('0177.0.0.1'), 'shared server'],
            'local 2130706433:3306' => [$at('2130706433'), 'shared server'],
            'local 127.255.255.254:3306' => [$at('127.255.255.254'), 'shared server'],
            'local 0.0.0.0:3306' => [$at('0.0.0.0'), 'shared server'],
            'local 0:3306' => [$at('0'), 'shared server'],
            'local localhost:3306' => [$at('LocalHost'), 'shared server'],
            'local localhost.:3306' => [$at('localhost.'), 'shared server'],
            'local x.localhost:3306' => [$at('db.localhost'), 'shared server'],
            'local ::1:3306' => [$at('::1'), 'shared server'],
            'local [::1]:3306' => [$at('[::1]'), 'shared server'],
            'local 0:0:0:0:0:0:0:1:3306' => [$at('0:0:0:0:0:0:0:1'), 'shared server'],
            'local :::3306' => [$at('::'), 'shared server'],
            'local ::ffff:127.0.0.1:3306' => [$at('::ffff:127.0.0.1'), 'shared server'],
            'local ::ffff:7f00:1:3306' => [$at('::ffff:7f00:1'), 'shared server'],
            'docker host alias:3306' => [$at('host.docker.internal'), 'shared server'],
            'docker gateway alias:3306' => [$at('gateway.docker.internal'), 'shared server'],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('refusedDeclarations')]
    public function test_an_incomplete_or_unsafe_declaration_is_refused_before_connecting(array $env, string $reason): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);

        DisposableMySql::configured($env);
    }

    public function test_this_machines_own_name_and_interface_addresses_on_3306_are_the_shared_server(): void
    {
        $this->assertTrue(DisposableMySql::isSharedEndpoint((string) gethostname(), 3306, []));
        $this->assertTrue(DisposableMySql::isSharedEndpoint('devbox', 3306, ['192.168.1.20'], ['192.168.1.20']), 'a name resolving to a local interface');
        $this->assertTrue(DisposableMySql::isSharedEndpoint('192.168.1.20', 3306, null, ['192.168.1.20']), 'a local interface literal');
        $this->assertTrue(DisposableMySql::isSharedEndpoint('fe80::1', 3306, null, ['FE80:0:0::1']), 'a local IPv6 interface, any notation');
        $this->assertTrue(DisposableMySql::isSharedEndpoint('alias', 3306, ['127.0.0.2'], []), 'a name resolving to loopback');
        $this->assertFalse(DisposableMySql::isSharedEndpoint('db', 3306, ['172.18.0.2'], ['172.18.0.3']), 'another container');
        $this->assertFalse(DisposableMySql::isSharedEndpoint('127.0.0.1', 33613, null, []), 'a dedicated port on loopback');
    }

    public function test_a_complete_declaration_of_a_dedicated_endpoint_is_accepted(): void
    {
        $this->assertSame(
            ['host' => '192.0.2.10', 'port' => '3306', 'user' => 'root', 'password' => '', 'marker' => 'tncms_disposable_run1', 'token' => self::TOKEN, 'allow' => ['suite_db', 'other']],
            DisposableMySql::configured(['TNCMS_TEST_MYSQL_ALLOW_SCHEMAS' => ' suite_db, ,other'] + self::DECLARED),
        );
        $this->assertSame('33613', DisposableMySql::configured(['TNCMS_TEST_MYSQL_HOST' => '127.0.0.1', 'TNCMS_TEST_MYSQL_PORT' => '033613', 'TNCMS_TEST_MYSQL_PASSWORD' => 'x'] + self::DECLARED)['port']);
        $maria = DisposableMySql::configured(['TNCMS_TEST_MARIADB_DISPOSABLE' => 'tncms_disposable_m', 'TNCMS_TEST_MARIADB_DISPOSABLE_TOKEN' => self::TOKEN, 'TNCMS_TEST_MARIADB_HOST' => '192.0.2.11', 'TNCMS_TEST_MARIADB_PORT' => '3306', 'TNCMS_TEST_MARIADB_USER' => 'root'], 'TNCMS_TEST_MARIADB');
        $this->assertSame(['192.0.2.11', 'tncms_disposable_m'], [$maria['host'], $maria['marker']]);
    }

    public function test_only_a_marked_server_holding_nothing_but_owned_schemas_is_accepted(): void
    {
        $system = ['information_schema', 'mysql', 'performance_schema', 'sys'];

        $this->assertNull(DisposableMySql::ownershipProblem('tncms_disposable_run1', [...$system, 'tncms_disposable_run1', 'suite_db', 'cdq_scr1_1_abcdef', 'tncms_c19_0a0b', 'tncms_upgwin_1'], ['suite_db']));
        $this->assertStringContainsString('no marker schema', (string) DisposableMySql::ownershipProblem('tncms_disposable_run1', [...$system, 'cdq_scr1_1_abcdef'], []));
        $this->assertSame(
            'it holds schemas this run does not own: laravel_cms, suite_db',
            DisposableMySql::ownershipProblem('tncms_disposable_run1', [...$system, 'tncms_disposable_run1', 'laravel_cms', 'suite_db', 'cdq_scr1_9_000000'], []),
        );
    }

    public function test_only_the_harness_owner_row_proves_the_marker_was_created_for_this_run(): void
    {
        $this->assertNull(DisposableMySql::tokenProblem('tncms_disposable_run1', self::TOKEN, [self::TOKEN]));
        $this->assertStringContainsString('no tncms_disposable_owner table', (string) DisposableMySql::tokenProblem('tncms_disposable_run1', self::TOKEN, null));
        $this->assertStringContainsString("not this run's token", (string) DisposableMySql::tokenProblem('tncms_disposable_run1', self::TOKEN, []));
        $this->assertStringContainsString("not this run's token", (string) DisposableMySql::tokenProblem('tncms_disposable_run1', self::TOKEN, ['someone-elses-token-0000']));
        $this->assertStringContainsString("not this run's token", (string) DisposableMySql::tokenProblem('tncms_disposable_run1', self::TOKEN, [self::TOKEN, self::TOKEN]));
    }
}
