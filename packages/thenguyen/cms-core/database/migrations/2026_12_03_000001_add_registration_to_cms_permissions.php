<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Security\Rbac\CorePermissionClassification;

/**
 * Durable registration-safety metadata,
 * independent of delegation. NULL = unknown (never registration-safe). Core rows
 * are classified from code; extension rows stay unknown until their owner's
 * trusted lifecycle persists an explicit declaration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_permissions')) {
            return;
        }

        if (! Schema::hasColumn('cms_permissions', 'registration')) {
            Schema::table('cms_permissions', function (Blueprint $table): void {
                $table->string('registration', 16)->nullable()->after('delegation');
            });
        }

        app('cms.permission')->flushResolutionCache();
        CorePermissionClassification::persistCoreRows();
        $permissions = app('cms.permission');
        if (method_exists($permissions, 'classifyPersisted')) { // absent under a pre-patch web updater
            $permissions->classifyPersisted();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cms_permissions') && Schema::hasColumn('cms_permissions', 'registration')) {
            Schema::table('cms_permissions', function (Blueprint $table): void {
                $table->dropColumn('registration');
            });
        }

        app('cms.permission')->flushResolutionCache();
    }
};
