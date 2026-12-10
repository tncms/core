<?php

declare(strict_types=1);

namespace Tests\Feature\Security\R1;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;

/**
 * Self-service password and e-mail changes are audited in the
 * same transaction as the change, without recording any secret; when the audit cannot be
 * written the change does not persist.
 */
final class SelfServiceCredentialAuditTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private const CURRENT = 'r1-current-long-password';

    private const NEXT = 'r1-next-long-password-XYZ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** @return list<object> */
    private function events(string $action): array
    {
        return DB::table('cms_security_events')->where('action', $action)->get()->all();
    }

    public function test_a_self_service_password_change_is_audited_without_secrets(): void
    {
        $user = $this->userWithRole('subscriber', ['password' => self::CURRENT]);

        $this->actingAs($user)->post('/account/security/password', [
            'current_password' => self::CURRENT, 'password' => self::NEXT, 'password_confirmation' => self::NEXT,
        ])->assertRedirect();

        $this->assertTrue(Hash::check(self::NEXT, (string) $user->fresh()->password));
        $rows = $this->events('identity.password.change');
        $this->assertCount(1, $rows);
        $this->assertSame([(int) $user->getKey(), (int) $user->getKey(), 'self_service', 'succeeded'], [(int) $rows[0]->target_id, (int) $rows[0]->actor_id, $rows[0]->reason_code, $rows[0]->outcome]);

        $dump = json_encode(DB::table('cms_security_events')->get());
        foreach ([self::CURRENT, self::NEXT, (string) $user->fresh()->password, (string) $user->fresh()->remember_token] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $dump);
        }
    }

    public function test_a_self_service_email_change_is_audited(): void
    {
        $user = $this->userWithRole('subscriber', ['password' => self::CURRENT, 'email' => 'r1-before@example.test']);

        $this->actingAs($user)->post('/account/security/email', [
            'current_password' => self::CURRENT, 'email' => 'r1-after@example.test',
        ])->assertRedirect();

        $rows = $this->events('identity.email.self_change');
        $this->assertCount(1, $rows);
        // The audit contract stores e-mail addresses as hashes, never in clear.
        $before = json_decode((string) $rows[0]->before_state, true);
        $after = json_decode((string) $rows[0]->after_state, true);
        $this->assertSame([['email_hash'], ['email_hash']], [array_keys($before), array_keys($after)]);
        $this->assertNotSame($before['email_hash'], $after['email_hash']);
        foreach ([self::CURRENT, 'r1-before@example.test', 'r1-after@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) json_encode($rows));
        }
    }

    public function test_a_change_whose_audit_cannot_be_written_is_not_persisted(): void
    {
        $user = $this->userWithRole('subscriber', ['password' => self::CURRENT, 'email' => 'r1-keep@example.test']);
        $hash = (string) $user->password;
        // The audit write fails at the call site (portable: dropping the table is DDL, which
        // auto-commits on MySQL/MariaDB and would break the test transaction).
        $real = app('cms.security_audit');
        $audit = new class($real)
        {
            public int $mutations = 0;

            public function __construct(private object $real) {}

            public function recordMutation(mixed ...$args): void
            {
                $this->mutations++;

                throw new \TheNguyen\CMS\Security\AuditPersistenceException('audit unavailable (test)');
            }

            public function __call(string $method, array $args): mixed
            {
                return $this->real->{$method}(...$args);
            }
        };
        $this->app->instance('cms.security_audit', $audit);

        $this->actingAs($user)->post('/account/security/password', [
            'current_password' => self::CURRENT, 'password' => self::NEXT, 'password_confirmation' => self::NEXT,
        ]);
        // A fresh session: the failed password change leaves the old session's revision stamp
        // ahead of the database (fail-safe re-login), which would stop the e-mail request early.
        $this->flushSession();
        $this->actingAs($user->fresh())->post('/account/security/email', [
            'current_password' => self::CURRENT, 'email' => 'r1-lost@example.test',
        ]);

        $fresh = DB::table('users')->where('id', $user->getKey())->first();
        $this->assertSame(2, $audit->mutations, 'both changes reached the audit write');
        $this->assertSame([$hash, 'r1-keep@example.test'], [(string) $fresh->password, (string) $fresh->email]);
    }
}
