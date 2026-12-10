<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Serialization points for protected mutations.
 *
 * A protected transaction's FIRST statement updates its lock row. On MySQL/MariaDB
 * (InnoDB) that takes a row X-lock; on SQLite it takes the database write lock
 * before anything is read. Concurrent protected mutations therefore serialize and
 * re-check their invariants on committed data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cms_security_locks')) {
            Schema::create('cms_security_locks', function (Blueprint $table): void {
                $table->string('name', 64)->primary();
                $table->unsignedBigInteger('version')->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }

        DB::table('cms_security_locks')->insertOrIgnore([
            'name' => 'privileged-identity',
            'version' => 0,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_security_locks');
    }
};
