<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (API-02, API-10, API-12): API tokens (only the hash is kept), the request journal and idempotency keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('token_prefix', 8)->index();
            $table->char('token_hash', 64)->unique();
            $table->text('abilities');
            $table->text('allowed_ips')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('api_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('api_token_id')->nullable()->constrained('api_tokens')->nullOnDelete();
            $table->string('method', 8);
            $table->string('route', 64)->nullable();
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('items')->nullable();
            $table->unsignedInteger('changed')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index('created_at');
            $table->index(['api_token_id', 'created_at']);
        });

        Schema::create('api_idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('api_token_id')->constrained('api_tokens')->cascadeOnDelete();
            $table->string('key', 64);
            $table->char('body_sha256', 64);
            $table->string('state', 16);
            $table->text('response')->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->unique(['api_token_id', 'key']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_keys');
        Schema::dropIfExists('api_requests');
        Schema::dropIfExists('api_tokens');
    }
};
