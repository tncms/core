<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Trusted recovery of the authorization STATE: when the installed site
 * denies everything because the RBAC tables, the system roles or the security lock
 * row are missing, re-seed them. It never grants a role to anyone; follow with
 * cms:security:grant-super-admin or cms:security:create-super-admin.
 */
final class RecoverSecurityStateCommand extends Command
{
    protected $signature = 'cms:security:recover';

    protected $description = 'Restore missing system roles, permissions and security lock rows (never grants a role).';

    public function handle(SecurityAudit $audit): int
    {
        $context = SystemContext::console($this->getName() ?? 'cms:security:recover');

        if (! Schema::hasTable('cms_roles') || ! Schema::hasTable('cms_security_locks')) {
            $this->error('Security tables are missing: run php artisan migrate first.');

            return self::FAILURE;
        }

        if (! DB::table('cms_roles')->exists()) {
            // Empty RBAC state: seed the system roles (assigns no role to anyone).
            $this->call('db:seed', ['--class' => CmsRolePermissionSeeder::class, '--force' => true]);
        } elseif (! DB::table('cms_roles')->where('slug', 'super-admin')->exists()) {
            // Only the protected role is missing: recreate it without touching
            // customised grants of other roles.
            app('cms.permission')->syncDefaults();
            $roleId = DB::table('cms_roles')->insertGetId(['name' => 'Super Admin', 'slug' => 'super-admin', 'description' => 'Full, unrestricted access.', 'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
            $permissionIds = DB::table('cms_permissions')->where('slug', '!=', 'content.ownership.adopt')->pluck('id');
            DB::table('cms_role_permissions')->insert($permissionIds->map(fn ($id): array => ['role_id' => $roleId, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now()])->all());
        }
        foreach ([SerializedTransaction::PRIVILEGED_IDENTITY, SerializedTransaction::EXTENSION_STATE] as $lock) {
            DB::table('cms_security_locks')->insertOrIgnore(['name' => $lock, 'version' => 0, 'updated_at' => now()]);
        }
        app('cms.permission')->flushResolutionCache();

        $holders = (int) DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->join('users', 'users.id', '=', 'cms_role_user.user_id')
            ->where('cms_roles.slug', 'super-admin')
            ->count();

        $audit->recordOperation('security.state.recover', SecurityAudit::OUTCOME_SUCCEEDED, SecurityActor::system($context), null, null, ['super_admins' => $holders]);

        $this->info('Authorization state restored. Super Administrators: '.$holders.'.');

        if ($holders === 0) {
            $this->warn('No Super Administrator exists: run cms:security:grant-super-admin --confirm-ownership or cms:security:create-super-admin.');
        }

        return self::SUCCESS;
    }
}
