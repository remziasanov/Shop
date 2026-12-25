<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-123 (ML-01, ML-14, ET-04): mailings, the outbox of marketing messages and the edited mail templates. The outbox
 * holds no address, name or text (NF-122).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailings', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('code', 40)->unique();
            $table->json('channels');
            // `segment` with a null segment_id means the segment was deleted: such a mailing can never go to everyone.
            $table->string('audience', 16)->default('all');
            $table->foreignId('segment_id')->nullable()->constrained('customer_segments')->nullOnDelete();
            $table->string('subject', 150)->nullable();
            $table->string('preheader', 150)->nullable();
            $table->text('body')->nullable();
            $table->text('telegram_body')->nullable();
            $table->string('button_text', 64)->nullable();
            $table->string('button_url', 500)->nullable();
            $table->json('product_ids')->nullable();
            $table->string('promo_mode', 16)->default('none');
            $table->foreignId('promo_code_id')->nullable()->constrained('promo_codes')->nullOnDelete();
            $table->json('promo_params')->nullable();
            $table->unsignedSmallInteger('exclude_recent_days')->default(0);
            $table->dateTime('scheduled_at')->nullable();
            $table->unsignedTinyInteger('send_days')->default(7);
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('recipients_count')->default(0);
            $table->json('totals')->nullable();
            $table->json('prepare_state')->nullable();
            $table->dateTime('test_sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['status', 'id']);
        });

        Schema::create('marketing_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->string('channel', 16);
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('mailing_id')->nullable()->constrained('mailings')->cascadeOnDelete();
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->foreignId('promo_code_id')->nullable()->constrained('promo_codes')->nullOnDelete();
            $table->string('dedupe_key', 80)->unique();
            $table->unsignedTinyInteger('priority')->default(1);
            $table->string('status', 16)->default('queued');
            $table->string('skip_reason', 32)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('not_before')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('send_started_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'priority', 'id']);
            $table->index(['channel', 'sent_at']);
            // ML-03: the limits count from the moment sending started.
            $table->index(['channel', 'send_started_at']);
            $table->index(['customer_id', 'sent_at']);
            $table->index(['mailing_id', 'status']);
            $table->index(['kind', 'created_at']);
        });

        Schema::create('mail_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('subject', 150)->nullable();
            $table->text('intro')->nullable();
            $table->text('outro')->nullable();
            $table->text('telegram_body')->nullable();
            $table->json('previous')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            // ET-08: the last send fell back to the standard text.
            $table->dateTime('fallback_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_templates');
        Schema::dropIfExists('marketing_messages');
        Schema::dropIfExists('mailings');
    }
};
