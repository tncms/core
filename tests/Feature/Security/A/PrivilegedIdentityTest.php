<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Role-based Super Admin authority, removal of e-mail
 * authority, protected-role assignment and
 * the last-Super-Admin invariant.
 */
final class PrivilegedIdentityTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        app('cms.language')->create(['code' => 'en', 'name' => 'English', 'is_default' => true, 'is_active' => true, 'sort_order' => 1]);
        app('cms.language')->setCurrent('en');
        $this->seedRbac();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function service(): PrivilegedIdentityService
    {
        return app(PrivilegedIdentityService::class);
    }

    public function test_configured_email_grants_nothing_even_when_verified(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        config(['cms.super_admin_emails' => ['owner@example.test']]);

        $this->assertFalse($this->isSuper($user));
        $this->assertFalse(app('cms.permission')->userCan($user, 'plugins.install'));
        $this->assertFalse($user->fresh()->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_guest_registration_with_configured_email_gets_no_authority(): void
    {
        config(['cms.super_admin_emails' => ['owner@example.test']]);
        config(['cms.auth.registration_enabled' => true]);

        $this->post('/register', [
            'name' => 'Guest', 'email' => 'owner@example.test',
            'password' => 'long-password-1', 'password_confirmation' => 'long-password-1',
        ]);

        $created = User::query()->where('email', 'owner@example.test')->first();

        if ($created !== null) {
            $this->assertFalse($this->isSuper($created));
            $this->assertFalse($created->fresh()->canAccessPanel(Filament::getPanel('admin')));
        } else {
            $this->assertTrue(true, 'registration disabled in this configuration');
        }
    }

    public function test_role_holder_is_super_admin(): void
    {
        $owner = $this->userWithRole('super-admin');

        $this->assertTrue($this->isSuper($owner));
    }

    public function test_admin_cannot_grant_super_admin_through_the_form_or_livewire(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        // An Administrator account is a privileged
        // identity, so a non-Super-Admin cannot even open it in the user form
        // (Filament re-checks canEdit on every Livewire request).
        $this->get(UserResource::getUrl('edit', ['record' => $admin]))->assertForbidden();

        // The server-side authority refuses a forged grant independently:
        try {
            UserResource::syncRolesThroughAuthority($admin, [$this->roleId('admin'), $this->roleId('super-admin')]);
            $this->fail('forged super-admin sync accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('data.roles', $e->errors());
        }

        $this->assertFalse($this->isSuper($admin));
        $this->assertSame(0, DB::table('cms_security_events')->where('action', 'identity.super_admin.grant')->where('outcome', 'succeeded')->count());
        $this->assertGreaterThanOrEqual(1, DB::table('cms_security_events')->where('outcome', 'denied')->count());
    }

    public function test_admin_cannot_create_a_super_admin(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->set('data.name', 'Puppet')
            ->set('data.email', 'puppet@example.test')
            ->set('data.password', 'long-password-1')
            ->set('data.roles', [$this->roleId('super-admin')])
            ->call('create');

        $puppet = User::query()->where('email', 'puppet@example.test')->first();
        $this->assertTrue($puppet === null || ! $this->isSuper($puppet));
    }

    public function test_admin_cannot_edit_or_delete_a_super_admin_account(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->userWithRole('super-admin');
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $this->assertFalse(UserResource::canEdit($owner));
        $this->assertFalse(UserResource::canDelete($owner));
        $this->get(UserResource::getUrl('edit', ['record' => $owner]))->assertForbidden();

        $this->expectException(SecurityInvariantViolation::class);
        app('cms.user.deletion')->delete($owner, $admin);
    }

    public function test_super_admin_can_grant_and_revoke(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($owner);

        $this->service()->grantSuperAdmin($editor, $owner);
        $this->assertTrue($this->isSuper($editor));
        $this->assertSame(1, (int) $editor->fresh()->security_revision);

        $this->service()->revokeSuperAdmin($editor, $owner);
        $this->assertFalse($this->isSuper($editor));
        $this->assertSame(2, (int) $editor->fresh()->security_revision);

        $this->assertSame(2, DB::table('cms_security_events')->whereIn('action', ['identity.super_admin.grant', 'identity.super_admin.revoke'])->where('outcome', 'succeeded')->count());
    }

    public function test_super_admin_can_grant_through_the_form(): void
    {
        $owner = $this->userWithRole('super-admin');
        $editor = $this->userWithRole('editor');
        $this->reauth($owner);

        Livewire::test(EditUser::class, ['record' => $editor->getRouteKey()])
            ->set('data.roles', [$this->roleId('editor'), $this->roleId('super-admin')])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($this->isSuper($editor));
    }

    public function test_last_super_admin_cannot_be_revoked_or_deleted(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        try {
            $this->service()->revokeSuperAdmin($owner, SystemContext::console('test'));
            $this->fail('last super admin revoked');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('last_super_admin', $e->reasonCode());
        }

        try {
            app('cms.user.deletion')->delete($owner, $owner);
            $this->fail('last super admin deleted');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('last_super_admin', $e->reasonCode());
        }

        $this->assertTrue($this->isSuper($owner));
        $this->assertNotNull(User::query()->find($owner->id));
    }

    public function test_batch_deletion_cannot_remove_every_super_admin(): void
    {
        $a = $this->userWithRole('super-admin');
        $b = $this->userWithRole('super-admin');
        $this->reauth($a);

        $this->expectException(SecurityInvariantViolation::class);

        try {
            app('cms.user.deletion')->deleteMany([$a, $b], $a);
        } finally {
            $this->assertSame(2, User::query()->whereIn('id', [$a->id, $b->id])->count());
        }
    }

    public function test_super_admin_may_delete_another_super_admin_when_one_remains(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $result = app('cms.user.deletion')->delete($second, $owner);

        $this->assertTrue($result->wasDeleted());
        $this->assertSame(1, DB::table('cms_security_events')->where('action', 'identity.super_admin.delete')->count());
    }

    public function test_deleted_super_admin_leaves_no_role_row_and_never_counts(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->reauth($owner);

        app('cms.user.deletion')->delete($second, $owner);
        $this->assertSame(0, DB::table('cms_role_user')->where('user_id', $second->id)->count());

        // A stray role row of a missing account (legacy data) is not a Super Admin.
        DB::table('cms_role_user')->insert(['role_id' => $this->roleId('super-admin'), 'user_id' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, $this->service()->superAdminCount());
        $this->assertSame(1, app('cms.permission')->superAdminUserCount());

        try {
            app('cms.user.deletion')->delete($owner, $owner);
            $this->fail('the last real super admin was deleted');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('last_super_admin', $e->reasonCode());
        }
    }

    public function test_a_cancelled_delete_keeps_the_role_rows(): void
    {
        $owner = $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');
        $this->reauth($owner);

        User::deleting(static fn () => false);

        try {
            app('cms.user.deletion')->delete($second, $owner);
        } finally {
            User::flushEventListeners();
            User::boot();
        }

        $this->assertNotNull(User::query()->find($second->id));
        $this->assertTrue($this->isSuper($second));
    }

    public function test_deleting_a_super_admin_without_an_actor_is_refused(): void
    {
        $this->userWithRole('super-admin');
        $second = $this->userWithRole('super-admin');

        try {
            app('cms.user.deletion')->delete($second, null);
            $this->fail('actorless deletion of a super admin accepted');
        } catch (SecurityInvariantViolation $e) {
            $this->assertSame('protected_account', $e->reasonCode());
        }

        $this->assertNotNull(User::query()->find($second->id));
    }

    public function test_migration_and_installer_contexts_cannot_grant_through_console_capabilities(): void
    {
        $editor = $this->userWithRole('editor');

        $this->expectException(SecurityInvariantViolation::class);
        $this->service()->grantSuperAdmin($editor, SystemContext::migration('x'));
    }

    public function test_non_super_admin_cannot_use_the_service_directly(): void
    {
        $admin = $this->userWithRole('admin');
        $editor = $this->userWithRole('editor');

        $this->expectException(SecurityInvariantViolation::class);
        $this->service()->grantSuperAdmin($editor, $admin);
    }

    public function test_seeder_no_longer_grants_the_first_user(): void
    {
        DB::table('cms_role_user')->delete();
        $first = User::factory()->create();

        $this->seedRbac();

        $this->assertFalse($this->isSuper($first));
    }
}
