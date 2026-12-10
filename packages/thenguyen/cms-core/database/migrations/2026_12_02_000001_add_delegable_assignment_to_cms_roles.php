<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;

/**
 * Roles a delegated actor (users.create / users.edit
 * without Super Administrator authority) may assign or remove. Only a Super
 * Administrator changes the flag; never super-admin or admin; never a role
 * holding a non-delegable capability (re-checked at every assignment too).
 *
 * B-R1 (§6): on an existing site a built-in ordinary role is flagged only when
 * its permission membership is exactly the Core default
 * (CorePermissionClassification::DEFAULT_ROLE_PERMISSIONS, limited to rows that
 * exist). A customized role, a custom role, or any role merely named like a
 * default one stays non-delegable. Fresh installs are flagged by the seeder.
 */
return new class extends Migration
{
    public const COLUMN = 'is_delegable_assignment';

    public function up(): void
    {
        if (! Schema::hasTable('cms_roles') || ! Schema::hasTable('cms_permissions') || ! Schema::hasTable('cms_role_permissions')) {
            return;
        }

        if (Schema::hasColumn('cms_roles', self::COLUMN)) {
            return; // never overwrite a Super Administrator's later decision on a re-run
        }

        Schema::table('cms_roles', function (Blueprint $table): void {
            $table->boolean(self::COLUMN)->default(false)->after('is_system');
        });

        $existing = DB::table('cms_permissions')->pluck('slug')->all();

        foreach (CorePermissionClassification::DEFAULT_ROLE_PERMISSIONS as $slug => $defaults) {
            $roleId = DB::table('cms_roles')->where('slug', $slug)->value('id');

            if ($roleId === null) {
                continue;
            }

            $expected = array_values(array_intersect($defaults, $existing));
            $actual = DB::table('cms_role_permissions')
                ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
                ->where('cms_role_permissions.role_id', $roleId)
                ->pluck('cms_permissions.slug')->all();
            sort($expected);
            sort($actual);
            $unmodified = $expected === $actual
                && array_intersect($actual, CorePermissionClassification::NON_DELEGABLE) === [];

            DB::table('cms_roles')->where('id', $roleId)->update([self::COLUMN => $unmodified]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cms_roles') && Schema::hasColumn('cms_roles', self::COLUMN)) {
            Schema::table('cms_roles', function (Blueprint $table): void {
                $table->dropColumn(self::COLUMN);
            });
        }
    }
};
