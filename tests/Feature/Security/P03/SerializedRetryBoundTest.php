<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P03;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use TheNguyen\CMS\Security\SerializedTransaction;

/**
 * The serialized-transaction retry is
 * bounded, retries only lock contention, and commits a retried callback once.
 * No RefreshDatabase: the retry loop only runs at transaction level 0.
 */
final class SerializedRetryBoundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'packages/thenguyen/cms-core/database/migrations/2026_12_01_000002_create_cms_security_locks_table.php'])->assertSuccessful();
        // Portable DDL (the suite also runs on MySQL/MariaDB); no RefreshDatabase, so drop first.
        Schema::dropIfExists('p03_retry_probe');
        Schema::create('p03_retry_probe', function (Blueprint $table): void {
            $table->id();
            $table->text('note')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('p03_retry_probe');
        parent::tearDown();
    }

    private function driverError(int $code, string $message): QueryException
    {
        $pdo = new \PDOException("SQLSTATE[HY000]: General error: {$code} {$message}");
        $pdo->errorInfo = ['HY000', $code, $message];

        return new QueryException('mysql', 'update users', [], $pdo);
    }

    public function test_a_permanent_snapshot_conflict_is_retried_a_bounded_number_of_times(): void
    {
        $attempts = 0;

        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use (&$attempts): void {
                $attempts++;
                DB::table('p03_retry_probe')->insert(['note' => 'attempt']);

                throw $this->driverError(1020, 'Record has changed since last read');
            });
            $this->fail('a permanent conflict must surface');
        } catch (QueryException) {
        }

        $this->assertSame(SerializedTransaction::MAX_ATTEMPTS, $attempts);
        $this->assertSame(0, DB::table('p03_retry_probe')->count(), 'no attempt committed');
    }

    public function test_an_unrelated_database_error_is_not_retried(): void
    {
        $attempts = 0;

        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use (&$attempts): void {
                $attempts++;

                throw $this->driverError(1062, 'Duplicate entry');
            });
            $this->fail('the error must surface');
        } catch (QueryException) {
        }

        $this->assertSame(1, $attempts);
    }

    public function test_a_transient_conflict_commits_the_retried_callback_once(): void
    {
        $attempts = 0;

        $result = SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use (&$attempts): string {
            $attempts++;
            DB::table('p03_retry_probe')->insert(['note' => 'attempt '.$attempts]);

            if ($attempts === 1) {
                throw $this->driverError(1020, 'Record has changed since last read');
            }

            return 'committed';
        });

        $this->assertSame(['committed', 2], [$result, $attempts]);
        $this->assertSame(['attempt 2'], DB::table('p03_retry_probe')->pluck('note')->all(), 'the failed attempt left nothing');
    }

    public function test_a_nested_caller_is_never_retried(): void
    {
        $attempts = 0;

        try {
            DB::transaction(function () use (&$attempts): void {
                SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use (&$attempts): void {
                    $attempts++;

                    throw $this->driverError(1213, 'Deadlock found');
                });
            });
            $this->fail('the nested conflict must surface to the outer owner');
        } catch (QueryException) {
        }

        $this->assertSame(1, $attempts);
    }
}
