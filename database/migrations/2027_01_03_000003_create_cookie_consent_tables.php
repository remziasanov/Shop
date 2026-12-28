<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CK-14: the cookie consent journal and the texts the visitor saw.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cookie_consent_texts', function (Blueprint $table): void {
            $table->id();
            $table->char('hash', 64)->unique();
            $table->text('body');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('cookie_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->boolean('analytics');
            $table->boolean('marketing');
            $table->string('action', 16);
            $table->string('source', 16);
            $table->string('channel', 8);
            $table->char('text_hash', 64);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index('text_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cookie_consents');
        Schema::dropIfExists('cookie_consent_texts');
    }
};
