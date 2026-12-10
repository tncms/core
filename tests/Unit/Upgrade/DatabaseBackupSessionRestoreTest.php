<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\Upgrade\DatabaseBackup;

/**
 * On MariaDB 10.11 (no transaction_isolation variable) the snapshot pinned the
 * session to time_zone '+00:00' and never restored it, so the rest of the upgrade process read TIMESTAMP
 * values shifted by the server's offset (real bridge run: the identity cutover saw another fingerprint
 * and refused a valid approval). The pin/restore must survive a missing variable.
 */
final class DatabaseBackupSessionRestoreTest extends TestCase
{
    public function test_the_session_is_restored_when_transaction_isolation_does_not_exist(): void
    {
        $pdo = new MariaDb1011SessionPdo;
        $backup = (new \ReflectionClass(DatabaseBackup::class))->newInstanceWithoutConstructor();
        $pin = new \ReflectionMethod(DatabaseBackup::class, 'pinSession');
        $unpin = new \ReflectionMethod(DatabaseBackup::class, 'unpinSession');

        $prev = $pin->invoke($backup, $pdo);
        $this->assertContains("SET SESSION time_zone='+00:00'", $pdo->execs, 'pinned for a reproducible snapshot');

        $unpin->invoke($backup, $pdo, $prev);
        $this->assertContains("SET SESSION time_zone='SYSTEM'", $pdo->execs, 'time zone restored');
        $this->assertContains("SET SESSION sql_mode='STRICT_TRANS_TABLES'", $pdo->execs);
        $this->assertContains("SET SESSION tx_isolation='REPEATABLE-READ'", $pdo->execs, 'isolation restored through the MariaDB name');
        $this->assertContains('SET SESSION max_sort_length=1024', $pdo->execs);
    }
}

final class MariaDb1011SessionPdo extends PDO
{
    /** @var list<string> */
    public array $execs = [];

    private const SESSION = ['sql_mode' => 'STRICT_TRANS_TABLES', 'time_zone' => 'SYSTEM', 'tx_isolation' => 'REPEATABLE-READ', 'max_sort_length' => '1024'];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'transaction_isolation')) {
            throw new PDOException("SQLSTATE[HY000]: General error: 1193 Unknown system variable 'transaction_isolation'");
        }
        foreach (self::SESSION as $name => $value) {
            if (trim($query) === 'SELECT @@SESSION.'.$name) {
                return parent::query("SELECT '".$value."'");
            }
        }

        return parent::query($query);
    }

    public function exec(string $statement): int|false
    {
        $this->execs[] = $statement;

        return 0;
    }
}
