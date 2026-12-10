<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A0;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;
use TheNguyen\CMS\Security\AuditPersistenceException;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SerializationUnavailableException;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Security\SystemContextUnavailableException;

/**
 * Shared audit, serialized transactions, system context.
 */
final class SecurityFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function audit(): SecurityAudit
    {
        return app('cms.security_audit');
    }

    public function test_mutation_audit_requires_an_open_transaction(): void
    {
        // RefreshDatabase wraps the test in one transaction; leave it to prove the guard.
        DB::rollBack();

        try {
            $this->expectException(LogicException::class);
            $this->audit()->recordMutation('test.action', SecurityActor::guest());
        } finally {
            DB::beginTransaction();
        }
    }

    public function test_mutation_audit_row_is_sanitized(): void
    {
        DB::transaction(function (): void {
            $this->audit()->recordMutation('identity.test', SecurityActor::guest(), 'user', 7, ['email' => 'Owner@Example.test', 'password' => 'p@ss', 'roles' => ['admin']], ['api_key' => 'k', 'remember_token' => 't', 'state' => 'ok']);
        });

        $row = DB::table('cms_security_events')->where('action', 'identity.test')->first();
        $this->assertNotNull($row);
        $before = json_decode((string) $row->before_state, true);
        $after = json_decode((string) $row->after_state, true);

        $this->assertArrayNotHasKey('password', $before);
        $this->assertArrayNotHasKey('email', $before);
        $this->assertSame(SecurityAudit::hashIdentifier('owner@example.test'), $before['email_hash']);
        $this->assertSame(['admin'], $before['roles']);
        $this->assertSame(['state' => 'ok'], $after);
        $this->assertStringNotContainsString('Owner@Example.test', (string) $row->before_state);
        $this->assertSame('succeeded', $row->outcome);
        $this->assertSame('guest', $row->actor_kind);
    }

    public function test_audit_failure_rolls_back_the_protected_mutation(): void
    {
        $user = User::factory()->create(['name' => 'Before']);

        // Fail the audit INSERT without DDL (a table rename is an implicit commit
        // on MySQL/MariaDB and would break the test transaction).
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $query) use (&$fail): void {
            if ($fail && str_starts_with(ltrim($query), 'insert') && str_contains($query, 'cms_security_events')) {
                throw new \RuntimeException('simulated audit storage failure');
            }
        });

        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($user): void {
                DB::table('users')->where('id', $user->id)->update(['name' => 'After']);
                $this->audit()->recordMutation('identity.test', SecurityActor::guest(), 'user', $user->id);
            });
            $this->fail('Expected the audit failure to abort the transaction.');
        } catch (AuditPersistenceException) {
            // expected
        } finally {
            $fail = false;
        }

        $this->assertSame('Before', DB::table('users')->where('id', $user->id)->value('name'));
    }

    public function test_denials_are_rate_limited_and_never_throw(): void
    {
        Cache::flush();
        $actor = SecurityActor::guest();

        $this->assertTrue($this->audit()->recordDenial('identity.grant', $actor, 'user', 1, 'not_super_admin'));
        $this->assertFalse($this->audit()->recordDenial('identity.grant', $actor, 'user', 1, 'not_super_admin'));
        $this->assertTrue($this->audit()->recordDenial('identity.grant', $actor, 'user', 2, 'not_super_admin'));
        $this->assertSame(2, DB::table('cms_security_events')->where('outcome', 'denied')->count());

        Schema::rename('cms_security_events', 'cms_security_events_hidden');

        try {
            $this->assertFalse($this->audit()->recordDenial('identity.grant', $actor, 'user', 3, 'not_super_admin'));
        } finally {
            Schema::rename('cms_security_events_hidden', 'cms_security_events');
        }
    }

    public function test_denials_stop_at_the_hourly_cap(): void
    {
        Cache::flush();
        Cache::put('tncms:secdeny:h:'.gmdate('YmdH'), SecurityAudit::DENIAL_HOURLY_CAP, 3600);

        $this->assertFalse($this->audit()->recordDenial('identity.grant', SecurityActor::guest(), 'user', 99));
        $this->assertSame(0, DB::table('cms_security_events')->where('outcome', 'denied')->count());
    }

    public function test_serialized_transaction_takes_the_lock_row_first(): void
    {
        $before = (int) DB::table('cms_security_locks')->where('name', 'privileged-identity')->value('version');

        $result = SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, fn (): string => 'done');

        $this->assertSame('done', $result);
        $this->assertSame($before + 1, (int) DB::table('cms_security_locks')->where('name', 'privileged-identity')->value('version'));
    }

    public function test_missing_lock_row_fails_closed_without_running_the_callback(): void
    {
        DB::table('cms_security_locks')->where('name', 'privileged-identity')->delete();
        $ran = false;

        try {
            SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('Expected fail-closed.');
        } catch (SerializationUnavailableException) {
            // expected
        }

        $this->assertFalse($ran);
    }

    public function test_nested_serialized_transaction_rolls_back_to_its_savepoint(): void
    {
        $user = User::factory()->create(['name' => 'Outer']);

        DB::transaction(function () use ($user): void {
            try {
                SerializedTransaction::run(SerializedTransaction::PRIVILEGED_IDENTITY, function () use ($user): void {
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Inner']);
                    throw new \RuntimeException('abort inner');
                });
            } catch (\RuntimeException) {
                // the inner savepoint rolled back; the outer transaction continues
            }

            $this->assertSame('Outer', DB::table('users')->where('id', $user->id)->value('name'));
        });
    }

    public function test_contention_classification(): void
    {
        $this->assertTrue(SerializedTransaction::isContention(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')));
        $mysql = new \PDOException('Deadlock found when trying to get lock');
        $mysql->errorInfo = ['40001', 1213, 'Deadlock'];
        $this->assertTrue(SerializedTransaction::isContention($mysql));
        $this->assertFalse(SerializedTransaction::isContention(new \RuntimeException('other')));
    }

    public function test_system_context_is_narrow(): void
    {
        $console = SystemContext::console('cms:security:test');
        $this->assertTrue($console->allows(SystemContext::CAP_IDENTITY_RECOVERY));
        $this->assertFalse(SystemContext::migration('x')->allows(SystemContext::CAP_IDENTITY_RECOVERY));
        $this->assertFalse(SystemContext::migration('x')->allows(SystemContext::CAP_IDENTITY_BOOTSTRAP));

        User::factory()->create();

        $this->expectException(SystemContextUnavailableException::class);
        SystemContext::installer();
    }
}
