<?php

declare(strict_types=1);

namespace Tests\Feature\Security\B;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;

/**
 * The delegable-assignment flag is derived from the
 * actual permission membership on upgrade, never from a role slug or name.
 */
final class DelegableRoleMigrationTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('packages/thenguyen/cms-core/database/migrations/2026_12_02_000001_add_delegable_assignment_to_cms_roles.php');
    }

    /** An upgraded site: the column is absent, then the migration runs. */
    private function upgrade(): void
    {
        $m = $this->migration();
        $m->down();
        $m->up();
    }

    private function flag(string $slug): bool
    {
        return (bool) DB::table('cms_roles')->where('slug', $slug)->value('is_delegable_assignment');
    }

    public function test_fresh_installation_flags_the_unmodified_ordinary_roles(): void
    {
        $this->seedRbac();

        foreach (['editor' => true, 'author' => true, 'subscriber' => true, 'admin' => false, 'super-admin' => false] as $slug => $expected) {
            $this->assertSame($expected, $this->flag($slug), $slug);
        }
    }

    public function test_upgrade_with_unmodified_default_roles_flags_them(): void
    {
        $this->seedRbac();
        $this->upgrade();

        $this->assertTrue($this->flag('editor'));
        $this->assertTrue($this->flag('author'));
        $this->assertTrue($this->flag('subscriber'));
    }

    public function test_upgrade_with_a_customized_default_role_leaves_it_non_delegable(): void
    {
        $this->seedRbac();
        $editor = Role::query()->where('slug', 'editor')->firstOrFail();
        $editor->permissions()->attach(Permission::query()->where('slug', 'settings.manage')->value('id'));
        $subscriber = Role::query()->where('slug', 'subscriber')->firstOrFail();
        $subscriber->permissions()->attach(Permission::query()->where('slug', 'admin.access')->value('id'));
        $author = Role::query()->where('slug', 'author')->firstOrFail();
        $author->permissions()->detach(Permission::query()->where('slug', 'posts.edit')->value('id'));

        $this->upgrade();

        $this->assertFalse($this->flag('editor'), 'added permission');
        $this->assertFalse($this->flag('subscriber'), 'added permission');
        $this->assertFalse($this->flag('author'), 'removed permission: still customized');
    }

    public function test_upgrade_never_flags_a_default_slug_holding_a_non_delegable_capability(): void
    {
        $this->seedRbac();
        Role::query()->where('slug', 'author')->firstOrFail()->permissions()->attach(Permission::query()->where('slug', 'plugins.install')->value('id'));

        $this->upgrade();

        $this->assertFalse($this->flag('author'));
    }

    public function test_upgrade_leaves_custom_and_protected_roles_non_delegable(): void
    {
        $this->seedRbac();
        $this->customRole('helper', ['posts.view']);
        // A custom role that happens to be named like a default one.
        Role::query()->create(['name' => 'Editor', 'slug' => 'content-editor', 'is_system' => false]);

        $this->upgrade();

        $this->assertFalse($this->flag('helper'));
        $this->assertFalse($this->flag('content-editor'));
        $this->assertFalse($this->flag('admin'));
        $this->assertFalse($this->flag('super-admin'));
    }

    public function test_reseeding_keeps_a_super_admin_decision_and_never_flags_existing_roles(): void
    {
        $this->seedRbac();
        DB::table('cms_roles')->where('slug', 'editor')->update(['is_delegable_assignment' => false]);

        (new CmsRolePermissionSeeder)->run();

        $this->assertFalse($this->flag('editor'));
    }

    public function test_re_running_the_migration_keeps_a_super_admin_decision(): void
    {
        $this->seedRbac();
        $this->upgrade();
        DB::table('cms_roles')->where('slug', 'editor')->update(['is_delegable_assignment' => false]);

        $this->migration()->up(); // column already present: no re-classification

        $this->assertFalse((bool) DB::table('cms_roles')->where('slug', 'editor')->value('is_delegable_assignment'));
        $this->assertTrue((bool) DB::table('cms_roles')->where('slug', 'author')->value('is_delegable_assignment'));
    }

    public function test_a_flagged_role_customized_later_is_re_checked_at_assignment(): void
    {
        $this->seedRbac();
        Role::query()->where('slug', 'author')->firstOrFail()->permissions()->attach(Permission::query()->where('slug', 'settings.manage')->value('id'));
        app('cms.permission')->flushResolutionCache();
        $manager = $this->userManager();

        $this->assertRefused(\TheNguyen\CMS\Security\Rbac\DelegationPolicy::ROLE_EXCEEDS_ACTOR, fn () => $this->identities()->syncRoles($this->plainUser(), [$this->roleId('author')], $manager));
    }
}
