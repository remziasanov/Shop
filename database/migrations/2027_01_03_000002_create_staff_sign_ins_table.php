<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LJ-02 (D-379): the staff sign-in journal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_sign_ins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('login_hash', 64)->nullable();
            $table->string('channel', 16);
            $table->string('result', 16);
            $table->string('reason', 24)->nullable();
            $table->string('method', 16)->nullable();
            $table->string('ip', 45)->nullable();
            $table->char('device_hash', 64)->nullable();
            $table->boolean('new_device')->default(false);
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
            $table->index(['user_id', 'device_hash']);
            $table->index(['login_hash', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_sign_ins');
    }
};
