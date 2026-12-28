<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * One PHPUnit run per worktree and per database.
 *
 * The database lock is keyed by the connection the tests will actually use, resolved the way each test's
 * application resolves it (process env and phpunit.xml <env>, then .env / .env.<APP_ENV>, or the config cache),
 * in a separate process so this run's environment is not changed. A fork of the run (process isolation)
 * inherits TNCMS_PHPUNIT_RUN and skips locking only when that token is the live owner's.
 */
final class PhpunitRunLock
{
    public const REFUSED = 2;

    /** @return array<string,mixed>|null the resolved main connection, or null in a fork of an already-locked run */
    public static function acquire(string $root): ?array
    {
        $worktree = $root.'/storage/framework/testing/phpunit-run.lock';
        $inherited = getenv('TNCMS_PHPUNIT_RUN');
        if (\is_string($inherited) && $inherited !== '' && self::isLiveOwner($worktree, $inherited)) {
            return null;
        }

        $run = bin2hex(random_bytes(8)).' '.getmypid().'@'.gmdate('Y-m-d\TH:i:s\Z');
        self::hold($worktree, 'this worktree', $run);

        $connection = self::resolvedConnection($root);
        $key = $connection === null ? null : self::databaseKey($connection);
        if ($connection === null) {
            self::refuse('the database the tests will use could not be resolved; fix the configuration, then retry.');
        }
        if ($key !== null) {
            self::hold(sys_get_temp_dir().'/tncms-phpunit-locks/'.sha1($key).'.lock', "database {$key}", $run);
        }

        putenv('TNCMS_PHPUNIT_RUN='.$run);

        return $connection;
    }

    /**
     * Identity of a shared database, or null when the run cannot collide with another (in-memory SQLite).
     *
     * @param  array<string,mixed>  $c  a resolved connection config
     */
    public static function databaseKey(array $c): ?string
    {
        $driver = strtolower((string) ($c['driver'] ?? ''));
        if ($driver === 'sqlite') {
            $db = (string) ($c['database'] ?? '');
            if ($db === '' || $db === ':memory:' || str_contains($db, 'mode=memory')) {
                return null;
            }
            $real = realpath($db);

            return 'sqlite|'.strtolower(str_replace('\\', '/', $real === false ? $db : $real));
        }

        $host = $c['host'] ?? '127.0.0.1';
        $host = \is_array($host) ? (string) reset($host) : (string) $host;
        $host = strtolower($host === '' || $host === 'localhost' ? '127.0.0.1' : $host);
        $family = \in_array($driver, ['mysql', 'mariadb'], true) ? 'mysql' : $driver;

        return strtolower(implode('|', [$family, $host, (string) ($c['port'] ?? ''), (string) ($c['unix_socket'] ?? ''), (string) ($c['database'] ?? '')]));
    }

    /** @return array<string,mixed>|null the default connection as a test application resolves it */
    public static function resolvedConnection(string $root): ?array
    {
        $script = '$r = $argv[1]; require $argv[2]; $a = new Illuminate\Foundation\Application($r);'
            .' $a->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class, Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);'
            .' $d = (string) $a["config"]["database.default"]; echo json_encode((array) $a["config"]["database.connections.".$d]);';
        $ini = php_ini_loaded_file();
        $cmd = array_merge([PHP_BINARY], $ini === false ? [] : ['-c', $ini], ['-r', $script, $root, \dirname(__DIR__, 2).'/vendor/autoload.php']);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! \is_resource($proc)) {
            return null;
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $config = json_decode($out, true);

        return $code === 0 && \is_array($config) ? $config : null;
    }

    private static function isLiveOwner(string $file, string $token): bool
    {
        if (trim((string) @file_get_contents($file.'.owner')) !== $token) {
            return false; // a stale or copied token: not a fork of the run that owns this worktree now
        }
        $probe = @fopen($file, 'c+');
        if ($probe === false) {
            return false;
        }
        $free = flock($probe, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($probe, LOCK_UN);
        }
        fclose($probe);

        return ! $free;
    }

    private static function hold(string $file, string $what, string $run): void
    {
        @mkdir(\dirname($file), 0755, true);
        $handle = fopen($file, 'c+');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            $owner = trim((string) @file_get_contents($file.'.owner')); // Windows locks the lock file's bytes
            self::refuse("another PHPUnit run owns {$what} ({$file}; owner {$owner}). Stop it first, verify no process remains, then retry.");
        }
        @file_put_contents($file.'.owner', $run);
        $GLOBALS['__tncms_phpunit_locks'][] = $handle; // held until this process exits
    }

    private static function refuse(string $why): never
    {
        fwrite(STDERR, "Refusing to start: {$why}\n");
        exit(self::REFUSED);
    }
}
