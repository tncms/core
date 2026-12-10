<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The registration-eligibility flag,
 * default-deny. On upgrade only the Core `subscriber` role is flagged, and only
 * when it still holds no permission outside the Core registration-safe set
 * (exact membership, never inferred from the slug alone). Custom roles and an
 * already configured non-subscriber default role are never flagged: a Super
 * Administrator decides (preflight reports them). Runs only when it adds the
 * column, so a re-run never overwrites a later decision. No user is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_roles') || Schema::hasColumn('cms_roles', 'is_registration_eligible')) {
            return;
        }

        Schema::table('cms_roles', function (Blueprint $table): void {
            $table->boolean('is_registration_eligible')->default(false)->after('is_delegable_assignment');
        });

        $subscriber = DB::table('cms_roles')->where('slug', 'subscriber')->value('id');

        if ($subscriber === null) {
            return;
        }

        $slugs = DB::table('cms_role_permissions')
            ->join('cms_permissions', 'cms_permissions.id', '=', 'cms_role_permissions.permission_id')
            ->where('cms_role_permissions.role_id', $subscriber)
            ->pluck('cms_permissions.slug')
            ->map(static fn ($s): string => (string) $s)
            ->all();

        $safe = \TheNguyen\CMS\Security\Rbac\CorePermissionClassification::REGISTRATION_SAFE;

        if (array_diff($slugs, $safe) === []) {
            DB::table('cms_roles')->where('id', $subscriber)->update(['is_registration_eligible' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cms_roles') && Schema::hasColumn('cms_roles', 'is_registration_eligible')) {
            Schema::table('cms_roles', function (Blueprint $table): void {
                $table->dropColumn('is_registration_eligible');
            });
        }
    }
};
