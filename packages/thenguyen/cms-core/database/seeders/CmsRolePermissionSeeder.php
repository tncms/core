<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Seeds the baseline roles + permissions (v1.0.0-beta.3). Idempotent.
 *
 * Behaviour:
 *   1. Mirror the registered permission catalogue into cms_permissions.
 *   2. Create/update the four core roles and their permission grants.
 *
 * It never assigns a role to any user: the protected
 * super-admin role is granted only by the installer (owner bootstrap) or the
 * trusted `cms:security:grant-super-admin` / `cms:security:create-super-admin`
 * commands. (Until .41 the seeder granted it to the first user when no role links
 * existed.)
 */
class CmsRolePermissionSeeder extends Seeder
{
    /**
     * Default permission membership of the built-in ordinary roles. The list lives in
     * CorePermissionClassification so the delegable-flag migration never reads it from
     * a .41 copy of this class during a mixed-version upgrade.
     *
     * @var array<string, list<string>>
     */
    public const DEFAULT_ROLE_PERMISSIONS = CorePermissionClassification::DEFAULT_ROLE_PERMISSIONS;

    public function run(): void
    {
        if (! Schema::hasTable('cms_roles') || ! Schema::hasTable('cms_permissions')) {
            return;
        }

        // 1. Mirror the permission catalogue into the database.
        /** @var PermissionManager $permissions */
        $permissions = app('cms.permission');
        $permissions->syncDefaults();

        $allSlugs = Permission::query()->pluck('slug')->all();

        // 2. Create/update the core roles + their grants.
        // content.ownership.adopt is an explicit
        // operator grant: never synced onto any built-in role, super-admin
        // included (super-admin status does not imply it either).
        $explicitOnly = ['content.ownership.adopt'];
        $allSlugs = array_values(array_diff($allSlugs, $explicitOnly));

        $this->syncRole('super-admin', 'Super Admin', 'Full, unrestricted access.', true, $allSlugs);

        // trusted_scripts.manage is never granted to a
        // generic role: approving third-party JavaScript stays with super admins
        // until an owner assigns it to a dedicated role explicitly.
        $this->syncRole('admin', 'Administrator', 'Manage the whole site except role/user removal.', true, array_values(array_filter(
            $allSlugs,
            // Ownership-override and recovery rights
            // are never granted automatically; an owner grants them in Roles.
            static fn (string $slug): bool => ! in_array($slug, [
                'roles.manage', 'users.delete', 'trusted_scripts.manage',
                'posts.edit_others', 'posts.delete_others', 'pages.edit_others', 'pages.delete_others',
                'content.authority.recover',
            ], true),
        )));

        $this->syncRole('editor', 'Editor', 'Manage all content, media, taxonomy and menus.', false, self::DEFAULT_ROLE_PERMISSIONS['editor']);

        // Author: no post ownership scoping exists yet (documented limitation),
        // so authors can create/edit posts but not delete or publish them.
        $this->syncRole('author', 'Author', 'Write posts and upload media (no publish/delete).', false, self::DEFAULT_ROLE_PERMISSIONS['author']);

        // Subscriber: the safe default role for frontend registration
        // (v1.0.0-beta.7.1.14). No permissions at all — notably no admin.access —
        // so a registered frontend user can never reach the admin panel.
        $this->syncRole('subscriber', 'Subscriber', 'Default frontend account with no admin access.', false, self::DEFAULT_ROLE_PERMISSIONS['subscriber']);
    }

    /**
     * Create or update a role and replace its permission grants.
     *
     * @param  array<int, string>  $permissionSlugs
     */
    private function syncRole(string $slug, string $name, string $description, bool $isSystem, array $permissionSlugs): void
    {
        $role = Role::query()->firstOrNew(['slug' => $slug]);
        $role->name = $name;
        $role->description = $description;
        $role->is_system = $isSystem;

        // The built-in ordinary roles are assignable by
        // delegated actors; an existing role keeps the flag a Super Admin set.
        if (! $role->exists && Schema::hasColumn('cms_roles', Role::DELEGABLE_ASSIGNMENT)) {
            $role->setAttribute(Role::DELEGABLE_ASSIGNMENT, in_array($slug, Role::DEFAULT_DELEGABLE, true));
        }

        // Only the permission-less Subscriber starts
        // registration-eligible; an existing role keeps the flag a Super Admin set.
        if (! $role->exists && Schema::hasColumn('cms_roles', Role::REGISTRATION_ELIGIBLE)) {
            $role->setAttribute(Role::REGISTRATION_ELIGIBLE, $slug === 'subscriber' && $permissionSlugs === []);
        }

        $role->save();

        $ids = Permission::query()
            ->whereIn('slug', $permissionSlugs)
            ->pluck('id')
            ->all();

        $role->permissions()->sync($ids);
    }
}
