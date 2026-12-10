<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Rbac\DelegationPolicy;

/**
 * Privileged and out-of-scope accounts.
 */
final class ProtectedAccountTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_administrator_and_non_delegable_holders_are_privileged_identities(): void
    {
        $this->assertTrue($this->identities()->isPrivilegedIdentity($this->userWithRole('admin')));
        $this->assertTrue($this->identities()->isPrivilegedIdentity($this->userWithRole('super-admin')));
        $installer = $this->plainUser(null);
        $this->customRole('installer', ['plugins.install'])->users()->attach($installer->id);
        $this->assertTrue($this->identities()->isPrivilegedIdentity($installer));
        $this->assertFalse($this->identities()->isPrivilegedIdentity($this->userWithRole('editor')));
    }

    public function test_delegated_actor_cannot_change_a_privileged_accounts_email_or_password(): void
    {
        $manager = $this->userManager();
        $admin = $this->userWithRole('admin', ['email' => 'admin@example.test']);
        $hash = $admin->password;

        $this->assertRefused(DelegationPolicy::TARGET_PRIVILEGED, fn () => $this->identities()->updateAccount($admin, ['email' => 'taken@example.test'], null, $manager));
        $this->assertRefused(DelegationPolicy::TARGET_PRIVILEGED, fn () => $this->identities()->updateAccount($admin, ['password' => 'new-password-123'], null, $manager));

        $fresh = $admin->fresh();
        $this->assertSame('admin@example.test', $fresh->email);
        $this->assertSame($hash, $fresh->password);
    }

    public function test_privileged_account_pages_are_forbidden_to_a_delegated_actor_over_http_and_livewire(): void
    {
        $manager = $this->userManager();
        $admin = $this->userWithRole('admin');
        $this->actingAs($manager);

        $this->get(UserResource::getUrl('edit', ['record' => $admin]))->assertForbidden();
        Livewire::test(EditUser::class, ['record' => $admin->getRouteKey()])->assertForbidden();
    }

    public function test_target_with_authority_beyond_the_actor_is_out_of_scope(): void
    {
        $manager = $this->userManager();
        $richer = $this->plainUser(null);
        $this->customRole('settings-person', ['settings.manage'])->users()->attach($richer->id);
        app('cms.permission')->flushResolutionCache();

        $this->assertRefused(DelegationPolicy::TARGET_EXCEEDS_ACTOR, fn () => $this->identities()->updateAccount($richer, ['name' => 'X'], null, $manager));
        $this->assertFalse($this->identities()->mayManage($manager, $richer));
    }

    public function test_delegated_actor_manages_an_in_scope_account_with_audit(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $before = $this->revisionOf($target);

        $this->identities()->updateAccount($target, ['email' => 'moved@example.test', 'password' => 'another-password-9'], null, $manager);

        $fresh = $target->fresh();
        $this->assertSame('moved@example.test', $fresh->email);
        $this->assertTrue(Hash::check('another-password-9', $fresh->password));
        $this->assertGreaterThan($before, $this->revisionOf($target), 'credential change raises the revision (other sessions end)');
        $event = DB::table('cms_security_events')->where('action', 'identity.account.update')->first();
        $this->assertNotNull($event);
        $this->assertStringNotContainsString('another-password-9', json_encode($event));
        $this->assertStringNotContainsString('moved@example.test', json_encode($event), 'addresses are stored as keyed hashes');
    }

    public function test_super_admin_needs_recent_authentication_for_a_privileged_account(): void
    {
        $owner = $this->userWithRole('super-admin');
        $admin = $this->userWithRole('admin', ['email' => 'admin@example.test']);

        $this->actingAs($owner);
        $this->assertRefused('reauth_required', fn () => $this->identities()->updateAccount($admin, ['email' => 'admin2@example.test'], null, $owner));
        $this->assertSame('admin@example.test', $admin->fresh()->email);

        $this->reauth($owner);
        $this->identities()->updateAccount($admin, ['email' => 'admin2@example.test'], null, $owner);
        $this->assertSame('admin2@example.test', $admin->fresh()->email);
    }

    public function test_stale_recent_authentication_is_refused_after_a_security_revision_change(): void
    {
        $owner = $this->userWithRole('super-admin');
        $admin = $this->userWithRole('admin');
        $this->reauth($owner);

        // The actor's own security state changes (e.g. password reset elsewhere).
        DB::table('users')->where('id', $owner->id)->increment('security_revision');

        $this->assertRefused('reauth_required', fn () => $this->identities()->syncRoles($admin, [$this->roleId('editor')], $owner->fresh()));
        $this->assertSame(['admin'], $this->roleSlugsOf($admin));
    }

    public function test_users_delete_holder_deletes_ordinary_in_scope_accounts_only(): void
    {
        $remover = $this->userManager(canDelete: true);
        $ordinary = $this->plainUser();
        $admin = $this->userWithRole('admin');
        $richer = $this->plainUser(null);
        $this->customRole('settings-person', ['settings.manage'])->users()->attach($richer->id);
        app('cms.permission')->flushResolutionCache();

        $this->assertTrue(app('cms.user.deletion')->delete($ordinary, $remover)->wasDeleted());
        $this->assertRefused('protected_account', fn () => app('cms.user.deletion')->delete($admin, $remover));
        $this->assertRefused(DelegationPolicy::TARGET_EXCEEDS_ACTOR, fn () => app('cms.user.deletion')->delete($richer, $remover));
        $this->assertNotNull(User::query()->find($admin->id));
        $this->assertNotNull(User::query()->find($richer->id));
    }

    public function test_actor_without_users_delete_cannot_delete_through_the_authority(): void
    {
        $manager = $this->userManager(canDelete: false);
        $target = $this->plainUser();

        $this->assertRefused('not_authorized', fn () => app('cms.user.deletion')->delete($target, $manager));
        $this->assertNotNull(User::query()->find($target->id));
    }

    public function test_mixed_bulk_deletion_is_all_or_nothing(): void
    {
        $remover = $this->userManager(canDelete: true);
        $ordinary = $this->plainUser();
        $admin = $this->userWithRole('admin');

        $this->assertRefused('protected_account', fn () => app('cms.user.deletion')->deleteMany([$ordinary, $admin], $remover));
        $this->assertNotNull(User::query()->find($ordinary->id), 'authorized target kept: the batch is atomic');
        $this->assertNotNull(User::query()->find($admin->id));
    }

    public function test_deletion_without_an_actor_is_refused_for_privileged_targets(): void
    {
        $admin = $this->userWithRole('admin');

        $this->assertRefused('protected_account', fn () => app('cms.user.deletion')->delete($admin, null));
        $this->assertNotNull(User::query()->find($admin->id));
    }

    public function test_super_admin_deletes_a_privileged_account_with_recent_authentication_and_audit(): void
    {
        $owner = $this->userWithRole('super-admin');
        $admin = $this->userWithRole('admin');
        $this->actingAs($owner);

        $this->assertRefused('reauth_required', fn () => app('cms.user.deletion')->delete($admin, $owner));

        $this->reauth($owner);
        $this->assertTrue(app('cms.user.deletion')->delete($admin, $owner)->wasDeleted());
        $this->assertSame(1, $this->events('identity.privileged.delete'));
    }

    public function test_self_service_deletion_of_an_ordinary_account_stays_possible(): void
    {
        $subscriber = $this->plainUser();

        $this->assertTrue(app('cms.user.deletion')->delete($subscriber, $subscriber)->wasDeleted());
    }
}
