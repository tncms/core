<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Independent review findings.
 */
final class ReviewFindingsRegressionTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** Review finding (MEDIUM). */
    public function test_delegated_deletion_of_ordinary_accounts_is_audited_in_the_same_transaction(): void
    {
        $remover = $this->userManager(canDelete: true);
        $a = $this->plainUser();
        $b = $this->plainUser();

        app('cms.user.deletion')->deleteMany([$a, $b], $remover);
        $this->assertSame(2, $this->events('identity.user.delete'));

        $c = $this->plainUser();
        $fail = true;
        $this->failAuditInserts($fail);

        try {
            app('cms.user.deletion')->delete($c, $remover);
            $this->fail('deletion committed without its audit row');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        } finally {
            $fail = false;
        }

        $this->assertNotNull(User::query()->find($c->id), 'rolled back');
    }

    /** A Super Admin's deletion of an ordinary account is audited too. */
    public function test_super_admin_deletion_of_an_ordinary_account_is_audited(): void
    {
        $owner = $this->userWithRole('super-admin');

        app('cms.user.deletion')->delete($this->plainUser(), $owner);

        $this->assertSame(1, $this->events('identity.user.delete'));
    }

    /** Review finding (LOW/MEDIUM, self-service). */
    public function test_own_credential_change_through_the_admin_authority_needs_recent_authentication(): void
    {
        $manager = $this->userManager();
        $manager->forceFill(['email' => 'manager@example.test'])->save();
        $this->actingAs($manager);

        $this->assertRefused('reauth_required', fn () => $this->identities()->updateAccount($manager, ['email' => 'hijack@example.test'], null, $manager));
        $this->assertSame('manager@example.test', $manager->fresh()->email);

        // A non-credential change of one's own profile stays possible.
        $this->identities()->updateAccount($manager, ['name' => 'Renamed'], null, $manager);
        $this->assertSame('Renamed', $manager->fresh()->name);

        $this->reauth($manager);
        $this->identities()->updateAccount($manager, ['email' => 'mine@example.test'], null, $manager);
        $this->assertSame('mine@example.test', $manager->fresh()->email);
    }

    /** Review finding (LOW). */
    public function test_a_system_context_cannot_remove_the_last_super_admin_through_role_sync(): void
    {
        $owner = $this->userWithRole('super-admin');

        $this->assertRefused('last_super_admin', fn () => $this->identities()->syncRoles($owner, [], SystemContext::console('test')));
        $this->assertSame(['super-admin'], $this->roleSlugsOf($owner));
    }

    /** Protected slugs are fixed even on a non-system row. */
    public function test_protected_role_slug_cannot_be_renamed_when_the_row_is_not_marked_system(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        Role::query()->where('slug', 'super-admin')->update(['is_system' => false]);
        $super = Role::query()->where('slug', 'super-admin')->firstOrFail();

        app(RoleDefinitionService::class)->update($super, ['slug' => 'renamed'], [], false, $owner);

        $this->assertSame('super-admin', $super->fresh()->slug);
        $this->assertSame(1, $this->identities()->superAdminCount());
    }

    /** One submit may change own credentials and roles. */
    public function test_super_admin_may_change_own_password_and_roles_in_one_save(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->userWithRole('super-admin');
        $this->actingAs($owner);
        $this->reauth($owner);

        $this->identities()->updateAccount($owner, ['password' => 'a-new-password-7'], [$this->roleId('super-admin'), $this->roleId('editor')], $owner);

        $this->assertSame(['editor', 'super-admin'], $this->roleSlugsOf($owner));
    }
}
