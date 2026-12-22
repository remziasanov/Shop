<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BS-04: «Сообщить о поступлении» requests. `variant_key` = COALESCE(variant_id, 0) as in cart_items (NULLs never collide in a unique index).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->unsignedBigInteger('variant_key')->default(0);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->foreignId('telegram_account_id')->nullable()->constrained('telegram_accounts')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('email')->nullable();
            $table->string('recipient_key', 80);
            $table->dateTime('consent_at');
            $table->string('consent_ip', 45)->nullable();
            $table->dateTime('notified_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamps();

            $table->unique(['product_id', 'variant_key', 'recipient_key'], 'stock_subscriptions_unit_recipient_unique');
            $table->index(['notified_at', 'id']);
            $table->index('customer_id');
            $table->index('expires_at');
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_subscriptions');
    }
};
