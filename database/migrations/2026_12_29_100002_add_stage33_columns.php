<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-144: stage 33 columns. Existing rows take the defaults; no table is read row by row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('kind', 16)->default('simple');
            $table->string('bundle_price_mode', 16)->nullable();
            $table->decimal('bundle_discount', 12, 2)->nullable();
            $table->decimal('bundle_parts_price', 12, 2)->nullable();
            $table->unsignedInteger('bundle_version')->default(0);
            $table->string('bundle_issue', 24)->nullable();

            $table->index(['kind', 'id'], 'products_kind_index');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->boolean('is_bundle')->default(false);
        });

        Schema::table('order_return_items', function (Blueprint $table): void {
            $table->foreignId('order_item_component_id')->nullable()->constrained('order_item_components')->nullOnDelete();
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->unsignedInteger('bundle_qty')->nullable();
            $table->string('bundle_skus', 150)->nullable();
        });

        Schema::table('discount_rule_targets', function (Blueprint $table): void {
            $table->string('role', 12)->default('scope');
        });
    }

    public function down(): void
    {
        Schema::table('discount_rule_targets', function (Blueprint $table): void {
            $table->dropColumn('role');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropColumn(['bundle_qty', 'bundle_skus']);
        });

        Schema::table('order_return_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('order_item_component_id');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('is_bundle');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_kind_index');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'bundle_price_mode', 'bundle_discount', 'bundle_parts_price', 'bundle_version', 'bundle_issue']);
        });
    }
};
