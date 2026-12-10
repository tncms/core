<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Rbac\DelegationPolicy;

/**
 * Conservative delegated role assignment.
 */
final class RoleDelegationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_default_flags_mark_only_ordinary_built_in_roles_delegable(): void
    {
        $flags = DB::table('cms_roles')->pluck('is_delegable_assignment', 'slug')->map(fn ($v): bool => (bool) $v)->all();

        $this->assertSame(['admin' => false, 'author' => true, 'editor' => true, 'subscriber' => true, 'super-admin' => false], collect($flags)->sortKeys()->all());
    }

    public function test_delegated_manager_assigns_and_removes_a_delegable_role_within_its_authority(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $before = $this->revisionOf($target);

        $this->identities()->syncRoles($target, [$this->roleId('subscriber'), $this->roleId('editor')], $manager);
        $this->assertSame(['editor', 'subscriber'], $this->roleSlugsOf($target));
        $this->assertGreaterThan($before, $this->revisionOf($target), 'role change raises the target revision');
        $this->assertSame(1, $this->events('identity.roles.sync'));

        $this->identities()->syncRoles($target, [$this->roleId('subscriber')], $manager);
        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
    }

    public function test_delegated_manager_cannot_assign_protected_roles(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();

        $this->assertRefused(DelegationPolicy::ROLE_PROTECTED, fn () => $this->identities()->syncRoles($target, [$this->roleId('admin')], $manager));
        $this->assertRefused('not_super_admin', fn () => $this->identities()->syncRoles($target, [$this->roleId('super-admin')], $manager));
        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
        $this->assertGreaterThanOrEqual(1, DB::table('cms_security_events')->where('outcome', 'denied')->count(), 'denials recorded');
    }

    public function test_unflagged_and_over_reaching_roles_are_refused(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $unflagged = $this->customRole('helper', ['posts.view']);
        $overReach = $this->customRole('settings-helper', ['settings.manage'], delegable: true);
        $withN = $this->customRole('installer-helper', ['plugins.install'], delegable: true);

        $this->assertRefused(DelegationPolicy::ROLE_NOT_DELEGABLE, fn () => $this->identities()->syncRoles($target, [$unflagged->id], $manager));
        $this->assertRefused(DelegationPolicy::ROLE_EXCEEDS_ACTOR, fn () => $this->identities()->syncRoles($target, [$overReach->id], $manager));
        $this->assertRefused(DelegationPolicy::ROLE_HAS_NON_DELEGABLE_CAPABILITY, fn () => $this->identities()->syncRoles($target, [$withN->id], $manager));
        $this->assertRefused(DelegationPolicy::ROLE_MISSING, fn () => $this->identities()->syncRoles($target, [999999], $manager));
        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
    }

    public function test_self_promotion_is_refused(): void
    {
        $manager = $this->userManager();
        $current = DB::table('cms_role_user')->where('user_id', $manager->id)->pluck('role_id')->all();

        $this->assertRefused(DelegationPolicy::TARGET_SELF, fn () => $this->identities()->syncRoles($manager, [...$current, $this->roleId('editor')], $manager));
        $this->assertRefused('not_super_admin', fn () => $this->identities()->syncRoles($manager, [...$current, $this->roleId('super-admin')], $manager));
    }

    public function test_secondary_account_can_never_exceed_the_delegable_set(): void
    {
        $manager = $this->userManager();
        $this->actingAs($manager);

        // Create a puppet account with a protected role: refused before the row exists.
        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Puppet', 'email' => 'puppet@example.test', 'password' => 'secret-password-1', 'roles' => [$this->roleId('admin')]])
            ->call('create');
        $this->assertNull(User::query()->where('email', 'puppet@example.test')->first(), 'no account created');

        // With a delegable role it is created (roles + audit in one transaction) ...
        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Puppet', 'email' => 'puppet@example.test', 'password' => 'secret-password-1', 'roles' => [$this->roleId('editor')]])
            ->call('create')
            ->assertHasNoFormErrors();
        $puppet = User::query()->where('email', 'puppet@example.test')->firstOrFail();
        $this->assertSame(['editor'], $this->roleSlugsOf($puppet));
        $this->assertSame(1, $this->events('identity.account.create'));

        // ... and cannot be promoted further by the manager.
        $this->assertRefused(DelegationPolicy::ROLE_PROTECTED, fn () => $this->identities()->syncRoles($puppet, [$this->roleId('admin')], $manager));
    }

    public function test_livewire_role_tampering_on_an_in_scope_target_is_refused(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $this->actingAs($manager);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->set('data.roles', [$this->roleId('subscriber'), $this->roleId('admin')])
            ->call('save');

        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
        $this->assertSame(0, $this->events('identity.roles.sync'));
    }

    public function test_role_options_offered_to_a_delegated_manager_are_the_assignable_ones(): void
    {
        $manager = $this->userManager();
        $this->customRole('helper', ['posts.view'], delegable: true);

        $assignable = $this->identities()->assignableRoleIds($manager);
        $slugs = DB::table('cms_roles')->whereIn('id', $assignable)->orderBy('slug')->pluck('slug')->all();

        $this->assertSame(['author', 'editor', 'helper', 'subscriber'], $slugs);
        $this->assertNull($this->identities()->assignableRoleIds($this->userWithRole('super-admin')));
    }

    public function test_eligibility_is_re_evaluated_after_a_role_permission_change(): void
    {
        $manager = $this->userManager();
        $helper = $this->customRole('helper', ['posts.view'], delegable: true);
        $target = $this->plainUser();

        $this->identities()->syncRoles($target, [$this->roleId('subscriber'), $helper->id], $manager);

        // A Super Admin later widens the role beyond the manager's own authority.
        $helper->permissions()->attach(\TheNguyen\CMS\Models\Permission::query()->where('slug', 'settings.manage')->value('id'));
        app('cms.permission')->flushResolutionCache();

        // The holder now exceeds the manager, so it is out of scope; a fresh target
        // cannot receive the widened role either.
        $this->assertRefused(DelegationPolicy::TARGET_EXCEEDS_ACTOR, fn () => $this->identities()->syncRoles($target, [$this->roleId('subscriber')], $manager));
        $other = $this->plainUser();
        $this->assertRefused(DelegationPolicy::ROLE_EXCEEDS_ACTOR, fn () => $this->identities()->syncRoles($other, [$this->roleId('subscriber'), $helper->id], $manager));
    }

    public function test_administrator_keeps_legitimate_ordinary_user_administration(): void
    {
        $admin = $this->userWithRole('admin');
        $target = $this->plainUser();

        $this->identities()->syncRoles($target, [$this->roleId('author')], $admin);
        $this->assertSame(['author'], $this->roleSlugsOf($target));

        $this->actingAs($admin);
        $this->get(UserResource::getUrl('edit', ['record' => $target]))->assertOk();
    }

    public function test_actor_without_users_edit_cannot_use_the_service(): void
    {
        $editor = $this->userWithRole('editor');
        $target = $this->plainUser();

        $this->assertRefused('not_authorized', fn () => $this->identities()->syncRoles($target, [$this->roleId('author')], $editor));
    }

    public function test_stale_actor_authority_is_re_resolved_inside_the_transaction(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $this->assertTrue(app('cms.permission')->userCan($manager, 'users.edit'), 'memoised as authorized');

        // Concurrent demotion committed before the mutation (the memo is stale).
        DB::table('cms_role_user')->where('user_id', $manager->id)->delete();

        $this->assertRefused('not_authorized', fn () => $this->identities()->syncRoles($target, [$this->roleId('author')], $manager));
        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
    }

    public function test_a_role_change_ends_the_targets_other_sessions(): void
    {
        $target = $this->userWithRole('editor');
        $this->actingAs($target);
        $this->get('/admin')->assertOk();

        // Changed from another session by a delegated manager.
        $this->identities()->syncRoles($target, [$this->roleId('author')], $this->userManager());

        $this->get('/admin')->assertRedirect();
        $this->assertGuest();
    }

    public function test_audit_failure_rolls_back_the_role_change(): void
    {
        $manager = $this->userManager();
        $target = $this->plainUser();
        $before = $this->revisionOf($target);

        $fail = true;
        $this->failAuditInserts($fail);

        try {
            $this->identities()->syncRoles($target, [$this->roleId('editor')], $manager);
            $this->fail('role change committed without its audit row');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        } finally {
            $fail = false;
        }

        $this->assertSame(['subscriber'], $this->roleSlugsOf($target));
        $this->assertSame($before, $this->revisionOf($target));
    }
}
