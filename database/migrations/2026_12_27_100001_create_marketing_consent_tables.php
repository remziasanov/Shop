<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-123 (SB-05, SB-08): the consent text versions and the append-only consent journal. `marketing_message_id` has no
 * foreign key: the message log is pruned (ML-11) while the journal stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_consent_texts', function (Blueprint $table): void {
            $table->id();
            $table->string('label', 300);
            $table->foreignId('page_id')->nullable()->constrained('pages')->nullOnDelete();
            $table->char('page_hash', 64)->nullable();
            $table->dateTime('created_at')->nullable();
        });

        Schema::create('marketing_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->char('email_key', 64);
            $table->string('channel', 16);
            $table->string('action', 16);
            $table->string('source', 24);
            $table->foreignId('consent_text_id')->nullable()->constrained('marketing_consent_texts')->restrictOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('marketing_message_id')->nullable();
            // SB-10: why a staff member revoked (up to 200 characters); not copied to the admin journal.
            $table->string('reason', 200)->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['customer_id', 'id']);
            $table->index(['email_key', 'id']);
            $table->index(['action', 'created_at']);
            $table->index('marketing_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_consents');
        Schema::dropIfExists('marketing_consent_texts');
    }
};
