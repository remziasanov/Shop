<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (WH-02): webhook addresses, their messages and the marks of changed stock units.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // Encrypted: the address may hold a key of the receiver; the host is kept in clear for lists and search.
            $table->text('url');
            $table->string('url_host');
            $table->text('secret');
            $table->text('previous_secret')->nullable();
            $table->dateTime('previous_secret_until')->nullable();
            $table->text('events');
            $table->text('request_types');
            $table->boolean('with_contacts')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('failures_in_row')->default(0);
            $table->unsignedInteger('slow_in_row')->default(0);
            $table->unsignedInteger('failures_since_success')->default(0);
            $table->dateTime('failing_since')->nullable();
            $table->unsignedInteger('pause_step')->default(0);
            $table->dateTime('paused_until')->nullable();
            $table->dateTime('disabled_at')->nullable();
            $table->string('disabled_reason', 24)->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_failure_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('webhook_endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $table->string('event', 32);
            $table->char('event_uuid', 36);
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->mediumText('payload')->nullable();
            $table->char('payload_sha256', 64);
            $table->unsignedInteger('payload_bytes')->default(0);
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 24)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['webhook_endpoint_id', 'id']);
            $table->index('created_at');
            // The waiting `order.updated` of an order and the erasure of an anonymized customer look up by subject.
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('webhook_stock_marks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // COALESCE(variant_id, 0): the technical column of the unique index, as in cart_items (VR-12).
            $table->unsignedBigInteger('variant_key')->default(0);
            $table->dateTime('marked_at');

            $table->unique(['product_id', 'variant_key'], 'webhook_stock_marks_unit_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_stock_marks');
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
