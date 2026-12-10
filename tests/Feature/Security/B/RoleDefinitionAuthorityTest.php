<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Filament\Admin\Resources\RoleResource;
use App\Filament\Admin\Resources\RoleResource\Pages\EditRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\DelegationPolicy;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;

/**
 * Role definitions are Super Administrator only, with
 * recent authentication; system-role invariants hold even for a Super Admin.
 */
final class RoleDefinitionAuthorityTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function roles(): RoleDefinitionService
    {
        return app(RoleDefinitionService::class);
    }

    public function test_roles_manage_no_longer_opens_role_management(): void
    {
        $holder = $this->plainUser(null);
        $this->customRole('role-keeper', ['admin.access', 'roles.manage'])->users()->attach($holder->id);
        app('cms.permission')->flushResolutionCache();
        $this->actingAs($holder);

        $this->get(RoleResource::getUrl('index'))->assertForbidden();
        $this->get(RoleResource::getUrl('edit', ['record' => $this->roleId('editor')]))->assertForbidden();
        $this->assertRefused('not_super_admin', fn () => $this->roles()->update(Role::query()->findOrFail($this->roleId('editor')), [], ['users.delete'], true, $holder));
    }

    public function test_administrator_cannot_edit_roles_or_its_own_role(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $this->get(RoleResource::getUrl('index'))->assertForbidden();
        $adminRole = Role::query()->findOrFail($this->roleId('admin'));
        $this->assertRefused('not_super_admin', fn () => $this->roles()->update($adminRole, [], ['roles.manage', 'users.delete'], false, $admin));
        $this->assertFalse(DB::table('cms_role_permissions')->where('role_id', $adminRole->id)
            ->whereIn('permission_id', Permission::query()->whereIn('slug', ['roles.manage', 'users.delete'])->pluck('id'))->exists());
    }

    public function test_super_admin_needs_recent_authentication(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->actingAs($owner);

        $this->assertRefused('reauth_required', fn () => $this->roles()->create(['name' => 'Helper', 'slug' => 'helper'], ['posts.view'], false, $owner));
        $this->assertNull(Role::query()->where('slug', 'helper')->first());
    }

    public function test_super_admin_role_crud_is_audited_and_invalidates_holders(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);

        $role = $this->roles()->create(['name' => 'Helper', 'slug' => 'helper'], ['posts.view'], true, $owner);
        $this->assertTrue((bool) $role->fresh()->is_delegable_assignment);
        $holder = $this->plainUser(null);
        $role->users()->attach($holder->id);
        $before = $this->revisionOf($holder);

        $this->roles()->update($role, ['name' => 'Helper 2'], ['posts.view', 'posts.create'], true, $owner);
        $this->assertGreaterThan($before, $this->revisionOf($holder), 'permission change raises holder revisions');

        $this->roles()->delete($role, $owner);
        $this->assertNull(Role::query()->find($role->id));
        $this->assertSame(0, DB::table('cms_role_user')->where('role_id', $role->id)->count());
        $this->assertSame(1, $this->events('rbac.role.create'));
        $this->assertSame(1, $this->events('rbac.role.update'));
        $this->assertSame(1, $this->events('rbac.role.delete'));
    }

    public function test_system_invariants_hold_for_a_super_admin(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $super = Role::query()->findOrFail($this->roleId('super-admin'));
        $admin = Role::query()->findOrFail($this->roleId('admin'));

        $this->roles()->update($super, ['slug' => 'renamed'], [], false, $owner);
        $this->assertSame('super-admin', $super->fresh()->slug, 'system slug kept');
        $this->assertSame(Permission::query()->count(), $super->permissions()->count(), 'super-admin keeps every permission');

        $this->assertRefused(DelegationPolicy::ROLE_PROTECTED, fn () => $this->roles()->update($admin, [], $admin->permissions()->pluck('slug')->all(), true, $owner));
        $this->assertRefused(DelegationPolicy::ROLE_PROTECTED, fn () => $this->roles()->update($super, [], [], true, $owner));
        $this->assertRefused('system_role', fn () => $this->roles()->delete($admin, $owner));
        $this->assertFalse((bool) $admin->fresh()->is_delegable_assignment);
    }

    public function test_a_delegable_role_cannot_receive_a_non_delegable_capability(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $editor = Role::query()->findOrFail($this->roleId('editor'));
        $before = $editor->permissions()->pluck('slug')->sort()->values()->all();

        $this->assertRefused(DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY, fn () => $this->roles()->update($editor, [], [...$before, 'plugins.install'], true, $owner));
        $this->assertSame($before, $editor->permissions()->pluck('slug')->sort()->values()->all(), 'rolled back');

        // Allowed when the role stops being delegable in the same change.
        $this->roles()->update($editor, [], [...$before, 'plugins.install'], false, $owner);
        $this->assertFalse((bool) $editor->fresh()->is_delegable_assignment);
    }

    public function test_livewire_edit_by_super_admin_goes_through_the_authority(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $author = Role::query()->findOrFail($this->roleId('author'));

        Livewire::test(EditRole::class, ['record' => $author->getRouteKey()])
            ->set('data.name', 'Writer')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Writer', $author->fresh()->name);
        $this->assertSame(1, $this->events('rbac.role.update'));
    }

    public function test_audit_failure_rolls_back_the_role_change(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $author = Role::query()->findOrFail($this->roleId('author'));
        $before = $author->permissions()->pluck('slug')->sort()->values()->all();

        $fail = true;
        $this->failAuditInserts($fail);

        try {
            $this->roles()->update($author, ['name' => 'Changed'], ['posts.view'], true, $owner);
            $this->fail('role change committed without its audit row');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        } finally {
            $fail = false;
        }

        $this->assertSame('Author', $author->fresh()->name);
        $this->assertSame($before, $author->permissions()->pluck('slug')->sort()->values()->all());
    }
}
