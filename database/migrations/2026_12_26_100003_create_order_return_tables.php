<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RT-03, RT-04 (NF-112): returns of completed orders and their lines. A return keeps no name or contacts of the buyer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 20)->unique();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('draft');
            $table->string('reason', 16);
            $table->string('reason_comment', 500)->nullable();
            $table->decimal('goods_amount', 12, 2)->default(0);
            $table->decimal('delivery_refund', 12, 2)->default(0);
            $table->decimal('refund_amount', 12, 2)->default(0);
            // The payment journal row (RT-13). No foreign key: payment rows are only removed with their order, which
            // removes the return too.
            $table->unsignedBigInteger('refund_payment_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['status', 'posted_at']);
        });

        Schema::create('order_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('order_returns')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            // Snapshots: no foreign keys, the values stay after a product is gone.
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedInteger('qty');
            $table->string('disposition', 16);
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->unsignedInteger('restocked_qty')->default(0);

            $table->index('return_id', 'order_return_items_return_index');
            $table->index('order_item_id', 'order_return_items_item_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_return_items');
        Schema::dropIfExists('order_returns');
    }
};
