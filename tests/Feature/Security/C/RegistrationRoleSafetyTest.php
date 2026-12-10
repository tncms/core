<?php

declare(strict_types=1);

namespace Tests\Feature\Security\C;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\RoleDefinitionService;
use TheNguyen\CMS\Security\Registration\RegistrationRolePolicy;
use TheNguyen\CMS\Security\Registration\RegistrationRoleService;

/**
 * A public registration only ever
 * receives an eligible role, checked at configuration, role mutation, consumption
 * and migration; otherwise it falls back to an eligible Subscriber or is refused.
 */
final class RegistrationRoleSafetyTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        config(['cms.auth.registration_enabled' => true]);
    }

    private function service(): RegistrationRoleService
    {
        return app(RegistrationRoleService::class);
    }

    private function roles(): RoleDefinitionService
    {
        return app(RoleDefinitionService::class);
    }

    /** Fixture-only direct write of the stored setting (legacy or tampered state). */
    private function storeDefaultRole(int $roleId): void
    {
        DB::table('cms_settings')->updateOrInsert(['group' => 'auth', 'key' => 'default_role_id'], [
            'value' => (string) $roleId, 'type' => 'integer', 'autoload' => true, 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        settings()->clearCache();
    }

    private function register(string $email): \Illuminate\Testing\TestResponse
    {
        return $this->post('/register', [
            'name' => 'Visitor', 'email' => $email,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ]);
    }

    /** @return list<string> */
    private function rolesOfEmail(string $email): array
    {
        $user = User::query()->where('email', $email)->first();

        return $user === null ? [] : $this->roleSlugsOf($user);
    }

    private function eligibleCustomRole(string $slug): Role
    {
        $role = $this->customRole($slug, ['media.view_own', 'media.upload_own']);
        $role->forceFill([Role::REGISTRATION_ELIGIBLE => true])->save();

        return $role;
    }

    public function test_subscriber_is_eligible_and_receives_registrations_by_default(): void
    {
        $this->assertTrue($this->service()->isEligible($this->roleId('subscriber')));
        $this->register('a@example.test');
        $this->assertSame(['subscriber'], $this->rolesOfEmail('a@example.test'));
    }

    public function test_configuration_refuses_protected_unflagged_and_unsafe_roles(): void
    {
        $super = $this->userWithRole('super-admin');
        $this->reauth($super);

        $this->assertRefused(RegistrationRolePolicy::PROTECTED_ROLE, fn () => $this->service()->configure($super, $this->roleId('admin')));
        $this->assertRefused(RegistrationRolePolicy::PROTECTED_ROLE, fn () => $this->service()->configure($super, $this->roleId('super-admin')));
        $this->assertRefused(RegistrationRolePolicy::NOT_FLAGGED, fn () => $this->service()->configure($super, $this->roleId('editor')));
        $this->assertRefused(RegistrationRolePolicy::ROLE_MISSING, fn () => $this->service()->configure($super, 999999));

        // A flagged role that later gained an unsafe permission by a direct write.
        $tainted = $this->eligibleCustomRole('tainted');
        DB::table('cms_role_permissions')->insert(['role_id' => $tainted->id, 'permission_id' => DB::table('cms_permissions')->where('slug', 'users.view')->value('id')]);
        app('cms.permission')->flushResolutionCache();
        $this->assertRefused(RegistrationRolePolicy::UNSAFE_PERMISSION, fn () => $this->service()->configure($super, $tainted->id));

        $this->assertNull(DB::table('cms_settings')->where('group', 'auth')->where('key', 'default_role_id')->value('value'));
        $this->assertGreaterThan(0, $this->events('settings.registration_role.update', 'denied'));
    }

    public function test_configuration_requires_a_super_administrator_with_recent_authentication(): void
    {
        $members = $this->eligibleCustomRole('members');
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');

        $this->actingAs($admin);
        $this->assertRefused('not_super_admin', fn () => $this->service()->configure($admin, $members->id));
        $this->actingAs($super);
        $this->assertRefused('reauth_required', fn () => $this->service()->configure($super, $members->id));

        $this->reauth($super);
        $this->service()->configure($super, $members->id);
        $this->assertSame($members->id, $this->service()->configuredRoleId());
        $this->assertSame(1, $this->events('settings.registration_role.update'));

        auth()->logout();
        $this->register('m@example.test');
        $this->assertSame(['members'], $this->rolesOfEmail('m@example.test'));
    }

    public function test_a_stored_administrator_role_is_never_granted(): void
    {
        $this->storeDefaultRole($this->roleId('admin'));

        $this->register('legacy@example.test');

        $this->assertSame(['subscriber'], $this->rolesOfEmail('legacy@example.test'));
        $this->assertSame(1, $this->events('registration.default_role', 'denied'));
    }

    public function test_a_filter_returning_a_privileged_role_is_revalidated(): void
    {
        add_filter('cms.auth.default_role_id', fn () => $this->roleId('super-admin'));

        $this->register('filter@example.test');

        $this->assertSame(['subscriber'], $this->rolesOfEmail('filter@example.test'));
    }

    public function test_an_ineligible_subscriber_fallback_refuses_registration_without_writing(): void
    {
        DB::table('cms_roles')->where('slug', 'subscriber')->update([Role::REGISTRATION_ELIGIBLE => false]);
        $this->storeDefaultRole($this->roleId('admin'));
        $users = User::query()->count();

        $this->register('nobody@example.test')->assertSessionHasErrors('email');

        $this->assertSame($users, User::query()->count(), 'no account without an eligible role');
        $this->assertSame(1, $this->events('registration.unavailable', 'denied'));
    }

    public function test_a_subscriber_with_an_unsafe_permission_is_not_a_fallback(): void
    {
        DB::table('cms_role_permissions')->insert(['role_id' => $this->roleId('subscriber'), 'permission_id' => DB::table('cms_permissions')->where('slug', 'admin.access')->value('id')]);
        app('cms.permission')->flushResolutionCache();

        $this->register('unsafe@example.test')->assertSessionHasErrors('email');
        $this->assertSame([], $this->rolesOfEmail('unsafe@example.test'));
    }

    public function test_a_missing_subscriber_is_never_created_silently(): void
    {
        DB::table('cms_roles')->where('slug', 'subscriber')->delete();

        $this->register('missing@example.test')->assertSessionHasErrors('email');

        $this->assertFalse(Role::query()->where('slug', 'subscriber')->exists());
        $this->assertNull(app('cms.frontend_auth')->safeFrontendRole());
        $this->assertNull(app('cms.frontend_auth')->defaultRoleId());
    }

    public function test_the_configured_role_cannot_be_made_ineligible_or_deleted(): void
    {
        $members = $this->eligibleCustomRole('members');
        $super = $this->userWithRole('super-admin');
        $this->reauth($super);
        $this->service()->configure($super, $members->id);
        $slugs = ['media.view_own', 'media.upload_own'];

        $this->assertRefused('registration_role_in_use', fn () => $this->roles()->update($members->fresh(), [], [...$slugs, 'posts.create'], false, $super));
        $this->assertRefused('registration_role_in_use', fn () => $this->roles()->update($members->fresh(), [], $slugs, false, $super, false));
        $this->assertRefused('registration_role_in_use', fn () => $this->roles()->delete($members->fresh(), $super));

        $this->assertTrue($this->service()->isEligible($members->id));
        $this->assertNotContains('posts.create', $members->fresh()->permissions()->pluck('slug')->all());

        // After choosing another registration role the change is allowed.
        $this->service()->configure($super, null);
        $this->roles()->update($members->fresh(), [], [...$slugs, 'posts.create'], false, $super, false);
        $this->assertFalse($this->service()->isEligible($members->id));
    }

    public function test_the_flag_is_super_administrator_only_and_never_on_unsafe_or_protected_roles(): void
    {
        $super = $this->userWithRole('super-admin');
        $this->reauth($super);

        $this->assertRefused(RegistrationRolePolicy::UNSAFE_PERMISSION, fn () => $this->roles()->create(['name' => 'Bad', 'slug' => 'bad'], ['users.view'], false, $super, true));
        $this->assertRefused(RegistrationRolePolicy::UNSAFE_PERMISSION, fn () => $this->roles()->create(['name' => 'Bad', 'slug' => 'bad'], ['posts.create'], false, $super, true));
        $this->assertFalse(Role::query()->where('slug', 'bad')->exists());

        $editor = Role::query()->findOrFail($this->roleId('editor'));
        $this->assertRefused(RegistrationRolePolicy::UNSAFE_PERMISSION, fn () => $this->roles()->update($editor, [], $editor->permissions()->pluck('slug')->all(), true, $super, true));

        $role = $this->roles()->create(['name' => 'Readers', 'slug' => 'readers'], ['media.view_own'], false, $super, true);
        $this->assertTrue($this->service()->isEligible($role->id));
        $this->assertFalse(in_array(Role::REGISTRATION_ELIGIBLE, $role->getFillable(), true), 'never mass-assignable');
    }

    /** Review F3: a flagged role (not the configured one) cannot silently gain an unsafe permission. */
    public function test_a_flagged_role_cannot_keep_its_flag_while_gaining_an_unsafe_permission(): void
    {
        $super = $this->userWithRole('super-admin');
        $this->reauth($super);
        $readers = $this->eligibleCustomRole('readers');

        $this->assertRefused(RegistrationRolePolicy::UNSAFE_PERMISSION, fn () => $this->roles()->update($readers, [], ['media.view_own', 'media.upload_own', 'posts.create'], false, $super));
        $this->assertEqualsCanonicalizing(['media.upload_own', 'media.view_own'], $readers->fresh()->permissions()->pluck('slug')->all(), 'rolled back');
        $this->assertTrue((bool) $readers->fresh()->getAttribute(Role::REGISTRATION_ELIGIBLE));

        // Clearing the flag in the same change is allowed.
        $this->roles()->update($readers, [], ['media.view_own', 'media.upload_own', 'posts.create'], false, $super, false);
        $this->assertFalse((bool) $readers->fresh()->getAttribute(Role::REGISTRATION_ELIGIBLE));
        $this->assertFalse($this->service()->isEligible($readers->id));
    }

    public function test_migration_flags_only_a_permission_less_subscriber(): void
    {
        $migration = require base_path('packages/thenguyen/cms-core/database/migrations/2026_12_03_000002_add_registration_eligible_to_cms_roles.php');

        $this->customRole('custom-reader', ['media.view_own']);
        DB::table('cms_role_permissions')->insert(['role_id' => $this->roleId('subscriber'), 'permission_id' => DB::table('cms_permissions')->where('slug', 'posts.create')->value('id')]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('cms_roles', Role::REGISTRATION_ELIGIBLE));
        $migration->up();

        $this->assertSame([], DB::table('cms_roles')->where(Role::REGISTRATION_ELIGIBLE, true)->pluck('slug')->all(), 'a subscriber with an unsafe permission is not flagged');

        DB::table('cms_role_permissions')->where('role_id', $this->roleId('subscriber'))->delete();
        $migration->down();
        $migration->up();
        $this->assertSame(['subscriber'], DB::table('cms_roles')->where(Role::REGISTRATION_ELIGIBLE, true)->pluck('slug')->all());

        // Re-running never overwrites a later decision.
        DB::table('cms_roles')->where('slug', 'subscriber')->update([Role::REGISTRATION_ELIGIBLE => false]);
        $migration->up();
        $this->assertFalse((bool) DB::table('cms_roles')->where('slug', 'subscriber')->value(Role::REGISTRATION_ELIGIBLE));
    }

    public function test_the_role_metadata_tightening_is_seen_at_consumption(): void
    {
        $members = $this->eligibleCustomRole('members');
        $this->storeDefaultRole($members->id);

        // A permission held by the role loses its registration-safe status (it
        // becomes non-delegable in process): the next registration falls back.
        app('cms.permission')->register('media.upload_own', 'Upload own media', 'Media', null, true);
        $this->register('tight@example.test');

        $this->assertSame(['subscriber'], $this->rolesOfEmail('tight@example.test'));
    }

    public function test_the_binding_decision_reads_the_committed_configuration_not_a_cached_one(): void
    {
        $members = $this->eligibleCustomRole('members');
        $this->storeDefaultRole($members->id);
        $this->assertSame($members->id, $this->service()->configuredRoleId()); // autoload cache now holds `members`

        // Another process reconfigures registration to the fallback and commits;
        // this process's settings cache has not observed it yet.
        DB::table('cms_settings')->where('group', 'auth')->where('key', 'default_role_id')->delete();

        $this->register('fresh@example.test');

        $this->assertSame(['subscriber'], $this->rolesOfEmail('fresh@example.test'));
    }
}
