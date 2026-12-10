<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user security revision.
 *
 * Incremented whenever the user's password, email or privileged role membership
 * changes. Every authenticated request compares the revision stored in its session
 * with the current value and invalidates the session on mismatch.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'security_revision')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unsignedInteger('security_revision')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'security_revision')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('security_revision');
            });
        }
    }
};
