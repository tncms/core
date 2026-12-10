<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The serialization row for the extension state lists
 * (active plugins, installation errors, pending permission sync). A missing row fails
 * closed: the state write is refused until it is restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_security_locks')) {
            return;
        }

        DB::table('cms_security_locks')->insertOrIgnore([
            'name' => 'extension-state',
            'version' => 0,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('cms_security_locks')) {
            DB::table('cms_security_locks')->where('name', 'extension-state')->delete();
        }
    }
};
