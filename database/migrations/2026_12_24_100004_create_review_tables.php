<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RV-31: reviews, their photos and moderation journal, and the e-mail keys that refused review reminders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('variant_label')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            // RV-09: `c:{customer id}` or `e:` / `p:` with an HMAC of the contact, `x:{uuid}` once anonymized.
            $table->string('author_key', 80);
            $table->string('author_name', 60);
            $table->unsignedTinyInteger('rating');
            $table->text('body')->nullable();
            $table->string('status', 16)->default('pending');
            $table->json('flags')->nullable();
            $table->boolean('verified_purchase')->default(false);
            $table->string('reject_reason', 190)->nullable();
            $table->string('reject_comment', 300)->nullable();
            $table->text('reply')->nullable();
            $table->foreignId('replied_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('replied_at')->nullable();
            $table->foreignId('moderated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('moderated_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('edited_at')->nullable();
            $table->boolean('resubmitted')->default(false);
            $table->dateTime('consent_at');
            $table->timestamps();

            $table->unique(['product_id', 'author_key']);
            $table->index(['product_id', 'status', 'published_at']);
            $table->index(['status', 'created_at']);
            $table->index('customer_id');
        });

        Schema::create('review_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('reviews')->cascadeOnDelete();
            $table->string('path');
            $table->string('thumb_path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedSmallInteger('sort')->default(0);
        });

        Schema::create('review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('reviews')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('reason', 500)->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('review_request_optouts', function (Blueprint $table): void {
            $table->id();
            $table->string('email_key', 80)->unique();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_request_optouts');
        Schema::dropIfExists('review_events');
        Schema::dropIfExists('review_photos');
        Schema::dropIfExists('reviews');
    }
};
