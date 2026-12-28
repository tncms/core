<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ChildPhp;
use Tests\Support\PhpunitRunLock;

/**
 * While this run owns the worktree, a second PHPUnit run started in the same worktree
 * is refused before any test starts. The database lock follows the connection the
 * tests actually resolve to, not the process environment alone.
 */
final class PhpunitRunOwnershipTest extends TestCase
{
    /** @var list<string> */
    private array $sites = [];

    protected function tearDown(): void
    {
        foreach ($this->sites as $root) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($root);
        }
        parent::tearDown();
    }

    private function second(array $env = []): Process
    {
        $root = dirname(__DIR__, 2);
        $process = new Process([...ChildPhp::command(), $root.'/vendor/bin/phpunit', '--list-tests'], $root, ['TNCMS_PHPUNIT_RUN' => false] + $env, null, 120);
        $process->run();

        return $process;
    }

    public function test_a_second_run_in_this_worktree_is_refused(): void
    {
        $process = $this->second();

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('another PHPUnit run owns this worktree', $process->getErrorOutput());
    }

    public function test_the_database_key_names_the_server_and_schema_and_ignores_private_sqlite(): void
    {
        $mysql = ['driver' => 'mysql', 'host' => 'localhost', 'port' => '3306', 'database' => 'tn_a'];
        $this->assertSame(PhpunitRunLock::databaseKey($mysql), PhpunitRunLock::databaseKey(['driver' => 'mariadb', 'host' => '127.0.0.1'] + $mysql), 'same server, same schema');
        $this->assertNotSame(PhpunitRunLock::databaseKey($mysql), PhpunitRunLock::databaseKey(['database' => 'tn_b'] + $mysql));
        $this->assertNotSame(PhpunitRunLock::databaseKey($mysql), PhpunitRunLock::databaseKey(['port' => '33118'] + $mysql));
        $this->assertNull(PhpunitRunLock::databaseKey(['driver' => 'sqlite', 'database' => ':memory:']));
        $this->assertStringStartsWith('sqlite|', (string) PhpunitRunLock::databaseKey(['driver' => 'sqlite', 'database' => sys_get_temp_dir().'/x.sqlite']));
    }

    /** A config cache that points elsewhere than the environment wins, as it does for the tests' application. */
    public function test_the_lock_follows_the_resolved_connection_when_the_environment_differs(): void
    {
        $site = $this->site('tn_h3_resolved');
        $winner = $this->acquire($site, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
        $this->assertSame(0, $winner['code'], $winner['err']);
        $this->assertStringContainsString('mysql|127.0.0.1|3306||tn_h3_resolved', $winner['out']);

        $holder = $this->holdDatabase('mysql|127.0.0.1|3306||tn_h3_resolved');
        try {
            $other = $this->site('tn_h3_resolved');
            $refused = $this->acquire($other, ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'tn_h3_unrelated']);
            $this->assertSame(PhpunitRunLock::REFUSED, $refused['code'], 'the env names another schema, the resolved config collides');
            $this->assertStringContainsString('another PHPUnit run owns database', $refused['err']);

            $free = $this->acquire($this->site('tn_h3_elsewhere'), ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'tn_h3_resolved']);
            $this->assertSame(0, $free['code'], 'the env names the held schema, the resolved config does not collide: '.$free['err']);
        } finally {
            $holder->stop(0);
        }
    }

    public function test_a_stale_run_token_does_not_skip_the_locks(): void
    {
        $site = $this->site('tn_h3_token');
        $holder = $this->holdDatabase('mysql|127.0.0.1|3306||tn_h3_token');
        try {
            $r = $this->acquire($site, ['TNCMS_PHPUNIT_RUN' => 'deadbeef 1@2026-01-01T00:00:00Z']);
            $this->assertSame(PhpunitRunLock::REFUSED, $r['code'], "an exported token that is not the live owner's is ignored");
        } finally {
            $holder->stop(0);
        }
    }

    /** A fixture site whose config cache resolves the default connection to MySQL schema $db. */
    private function site(string $db): string
    {
        $root = $this->sites[] = sys_get_temp_dir().'/tncms-h3-runlock-'.bin2hex(random_bytes(4));
        @mkdir($root.'/bootstrap/cache', 0775, true);
        @mkdir($root.'/storage/framework/testing', 0775, true);
        file_put_contents($root.'/bootstrap/cache/config.php', '<?php return '.var_export([
            'app' => ['timezone' => 'UTC', 'env' => 'testing'],
            'database' => ['default' => 'mysql', 'connections' => ['mysql' => ['driver' => 'mysql', 'host' => 'localhost', 'port' => '3306', 'database' => $db]]],
        ], true).';');

        return $root;
    }

    /** @return array{code:int, out:string, err:string} */
    private function acquire(string $site, array $env): array
    {
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $p = new Process([...ChildPhp::command(), '-r', 'require $argv[1]; use Tests\Support\PhpunitRunLock as L; L::acquire($argv[2]);'
            .' echo L::databaseKey((array) L::resolvedConnection($argv[2]));', $autoload, $site],
            null, $env + ['TNCMS_PHPUNIT_RUN' => false], null, 120);
        $p->run();

        return ['code' => (int) $p->getExitCode(), 'out' => $p->getOutput(), 'err' => $p->getErrorOutput()];
    }

    /** Another run's database lock, held by an independent process until stopped. */
    private function holdDatabase(string $key): Process
    {
        $file = sys_get_temp_dir().'/tncms-phpunit-locks/'.sha1($key).'.lock';
        @mkdir(dirname($file), 0755, true);
        $p = new Process([...ChildPhp::command(), '-r', '$h = fopen($argv[1], "c+"); flock($h, LOCK_EX); echo "held
"; sleep(120);', $file]);
        $p->start();
        $p->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'held'));

        return $p;
    }
}
