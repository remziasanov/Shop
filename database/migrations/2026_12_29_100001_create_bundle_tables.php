<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** BN-03, BN-32 (NF-144): the composition of a bundle and its snapshot in a request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bundle_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bundle_id')->constrained('products')->cascadeOnDelete();
            // Restrict: a bundle must not silently lose a component and be sold without it (D-326).
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            // 0 without a variant, else the variant id: a unique index with NULL would not work (as in the cart, VR-12).
            $table->unsignedBigInteger('variant_key')->default(0);
            $table->unsignedSmallInteger('qty');
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->unique(['bundle_id', 'product_id', 'variant_key'], 'bundle_items_unit_unique');
            $table->index('product_id', 'bundle_items_product_index');
            $table->index('variant_id', 'bundle_items_variant_index');
        });

        Schema::create('order_item_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('sku', 100);
            $table->string('name', 500);
            $table->string('variant_label', 150)->nullable();
            $table->string('unit', 20);
            $table->unsignedSmallInteger('unit_qty');
            $table->unsignedInteger('qty');
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->unsignedInteger('stock_applied_qty')->default(0);
            $table->unsignedInteger('returned_qty')->default(0);
            $table->unsignedSmallInteger('position')->default(0);

            $table->index(['order_item_id', 'position'], 'order_item_components_item_index');
            $table->index('product_id', 'order_item_components_product_index');
            $table->index('variant_id', 'order_item_components_variant_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_components');
        Schema::dropIfExists('bundle_items');
    }
};
