<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared Core security audit.
 *
 * One row per security-relevant event. Protected database mutations write their
 * row inside the same transaction; denials are written separately and rate-limited.
 * The table never stores passwords, tokens, credentials or full protected values,
 * and it is not tamper-proof against trusted PHP or database operators.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cms_security_events')) {
            return;
        }

        Schema::create('cms_security_events', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('occurred_at')->index();
            $table->string('actor_kind', 16);
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->boolean('actor_was_super')->default(false);
            $table->string('action', 64);
            $table->string('outcome', 16);
            $table->string('target_type', 32)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent_hash', 64)->nullable();

            $table->index(['action', 'occurred_at']);
            $table->index(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_security_events');
    }
};
