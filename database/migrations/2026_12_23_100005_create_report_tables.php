<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RP-06 (D-236): daily sales aggregates, derived data that is rebuilt from the orders. The product rows have no foreign
 * keys and use 0 for «none», so a deleted product keeps its history and the unique index never holds duplicate NULLs.
 * The key of a dimension value is unique by its sha1: a 320-character utf8mb4 column does not fit the MySQL 5.7 key limit.
 * 320 holds source, medium and campaign of up to 100 characters each with separators (RP-06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_days', function (Blueprint $table): void {
            $table->id();
            $table->date('day')->unique();
            $table->dateTime('dirty_at')->nullable()->index();
            $table->dateTime('computed_at')->nullable();
        });

        Schema::create('report_daily_sales', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('dimension', 16);
            $table->string('dim_key', 320)->default('');
            $table->char('dim_hash', 40);
            $table->string('label', 255)->nullable();
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('items_qty')->default(0);
            foreach (['goods_total', 'discount_total', 'delivery_total', 'revenue', 'costed_goods_total', 'cost_total'] as $column) {
                $table->decimal($column, 12, 2)->default(0);
            }

            $table->unique(['day', 'dimension', 'dim_hash'], 'report_daily_sales_unique');
            $table->index(['dimension', 'day']);
        });

        Schema::create('report_daily_products', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->unsignedBigInteger('product_id')->default(0);
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedBigInteger('category_id')->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('qty')->default(0);
            $table->decimal('goods_total', 12, 2)->default(0);
            $table->unsignedInteger('costed_qty')->default(0);
            $table->decimal('costed_goods_total', 12, 2)->default(0);
            $table->decimal('cost_total', 12, 2)->default(0);

            $table->unique(['day', 'product_id', 'variant_id'], 'report_daily_products_unique');
            $table->index(['product_id', 'day']);
            $table->index(['category_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_daily_products');
        Schema::dropIfExists('report_daily_sales');
        Schema::dropIfExists('report_days');
    }
};
