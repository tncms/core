<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Only legitimate existing
 * identities holding the super-admin role count as effective Super Admins, in
 * every counting path, whatever stray role rows the database contains.
 */
final class EffectiveSuperAdminCountingTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function service(): PrivilegedIdentityService
    {
        return app(PrivilegedIdentityService::class);
    }

    private function assertEffectiveCount(int $expected): void
    {
        $this->assertSame($expected, $this->service()->superAdminCount(), 'PrivilegedIdentityService::superAdminCount');
        $this->assertSame($expected, app('cms.permission')->superAdminUserCount(), 'PermissionManager::superAdminUserCount');
    }

    private function insertRoleRow(int $roleId, int $userId): void
    {
        DB::table('cms_role_user')->insert(['role_id' => $roleId, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_role_row_of_a_deleted_account_never_counts_or_authorizes(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->insertRoleRow($this->roleId('super-admin'), 999999);

        $this->assertEffectiveCount(1);
        $this->assertTrue($this->isSuper($owner));

        // The orphan row cannot keep the invariant satisfied for the real holder.
        try {
            $this->service()->revokeSuperAdmin($owner, \TheNguyen\CMS\Security\SystemContext::console('rbac13'), 'rbac13');
            $this->fail('the last existing Super Admin was revoked');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('last_super_admin', $e->reasonCode());
        }
    }

    public function test_role_row_referencing_a_missing_role_is_rejected_by_the_database(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        $this->insertRoleRow(987654, (int) $user->id);
    }

    public function test_role_row_referencing_a_missing_role_never_counts_when_constraints_were_bypassed(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // PRAGMA foreign_keys is a no-op inside the RefreshDatabase transaction,
            // so the constraint cannot be bypassed here; MySQL/MariaDB runs this.
            $this->markTestSkipped('foreign keys cannot be disabled inside a SQLite transaction');
        }

        $owner = $this->userWithRole('super-admin');
        $user = User::factory()->create();

        Schema::disableForeignKeyConstraints();
        try {
            $this->insertRoleRow(987654, (int) $user->id);
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $this->assertEffectiveCount(1);
        $this->assertFalse($this->isSuper($user));
        $this->assertTrue($this->isSuper($owner));
    }

    public function test_duplicate_role_assignment_is_rejected_and_never_double_counted(): void
    {
        $owner = $this->userWithRole('super-admin');

        try {
            $this->insertRoleRow($this->roleId('super-admin'), (int) $owner->id);
            $this->fail('duplicate role assignment accepted');
        } catch (QueryException) {
            // cms_role_user_unique
        }

        // An account holding super-admin plus other roles is still one Super Admin.
        $this->insertRoleRow($this->roleId('editor'), (int) $owner->id);
        $this->assertEffectiveCount(1);

        try {
            $this->service()->revokeSuperAdmin($owner, \TheNguyen\CMS\Security\SystemContext::console('rbac13'), 'rbac13');
            $this->fail('the only Super Admin was revoked');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('last_super_admin', $e->reasonCode());
        }
    }

    public function test_users_are_not_soft_deleted_so_a_deleted_account_has_no_row(): void
    {
        // Soft-deleted identities are not applicable: the users model has no
        // SoftDeletes, so a deleted account leaves no row to join against.
        $this->assertNotContains(SoftDeletes::class, class_uses_recursive(User::class));
        $this->assertFalse(Schema::hasColumn('users', 'deleted_at'));
    }

    public function test_audit_failure_during_protected_deletion_rolls_everything_back(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $fail = true;
        DB::connection()->beforeExecuting(static function (string $query) use (&$fail): void {
            if ($fail && str_starts_with(ltrim($query), 'insert') && str_contains($query, 'cms_security_events')) {
                throw new \RuntimeException('simulated audit storage failure');
            }
        });

        try {
            app('cms.user.deletion')->delete($second, $owner);
            $this->fail('deletion succeeded without its audit record');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        } finally {
            $fail = false;
        }

        $this->assertNotNull(User::query()->find($second->id), 'account row restored');
        $this->assertSame(1, DB::table('cms_role_user')->where('user_id', $second->id)->where('role_id', $this->roleId('super-admin'))->count(), 'role row restored');
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'identity.super_admin.delete')->where('outcome', 'succeeded')->count());
        $this->assertEffectiveCount(2);
    }
}
