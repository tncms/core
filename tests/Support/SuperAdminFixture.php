<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use TheNguyen\CMS\Database\Seeders\CmsRolePermissionSeeder;

/**
 * Test-only Super Admin grant. Super Admin authority is
 * the protected `super-admin` role: an unseeded RBAC state denies everything
 * and configured e-mails confer nothing. Tests that need an all-powerful actor
 * seed the system roles (when absent) and attach the role directly.
 */
final class SuperAdminFixture
{
    public static function seedRbac(): void
    {
        if (! DB::table('cms_roles')->where('slug', 'super-admin')->exists()) {
            (new CmsRolePermissionSeeder)->run();
        }

        app('cms.permission')->flushResolutionCache();
    }

    public static function grant(Authenticatable $user): Authenticatable
    {
        self::seedRbac();
        $roleId = (int) DB::table('cms_roles')->where('slug', 'super-admin')->value('id');

        DB::table('cms_role_user')->insertOrIgnore([
            'role_id' => $roleId,
            'user_id' => $user->getAuthIdentifier(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app('cms.permission')->flushResolutionCache();

        return $user;
    }

    public static function grantEmail(string $email): void
    {
        self::seedRbac();
        $model = config('auth.providers.users.model', \App\Models\User::class);
        $user = $model::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->first();

        if ($user !== null) {
            self::grant($user);
        }
    }
}
