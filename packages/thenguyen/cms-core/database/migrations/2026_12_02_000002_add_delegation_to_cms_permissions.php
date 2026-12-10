<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;

/**
 * Durable, Core-owned permission security metadata.
 *
 * `delegation`: 'delegable' | 'non_delegable' | NULL (unknown). Written only by
 * the trusted registration path (PermissionManager::persist / syncDefaults),
 * never mass-assignable, never relaxed from non_delegable. Unknown never permits
 * delegation. Existing rows whose slug is registered in this process (Core, and
 * extensions active during the upgrade) are classified now; the rest stay unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_permissions')) {
            return;
        }

        if (! Schema::hasColumn('cms_permissions', 'delegation')) {
            Schema::table('cms_permissions', function (Blueprint $table): void {
                $table->string('delegation', 16)->nullable()->after('description');
            });
        }

        CorePermissionClassification::persistCoreRows();
        $permissions = app('cms.permission');
        if (method_exists($permissions, 'classifyPersisted')) { // absent under a pre-patch web updater
            $permissions->classifyPersisted();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cms_permissions') && Schema::hasColumn('cms_permissions', 'delegation')) {
            Schema::table('cms_permissions', function (Blueprint $table): void {
                $table->dropColumn('delegation');
            });
        }

        app('cms.permission')->flushResolutionCache();
    }
};
