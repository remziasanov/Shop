<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BN-57, NF-162: the buyer's choice of a variant inside a bundle. Existing rows take the defaults.
 *
 * Cart lines: the new unique key starts with cart_id, so it is created before the old one is dropped (the foreign key of
 * cart_id keeps an index all the time, as in the VR-12 migration); down() does the reverse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundle_items', function (Blueprint $table): void {
            $table->string('choice', 8)->default('none');
        });

        Schema::create('bundle_item_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bundle_item_id')->constrained('bundle_items')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();

            $table->unique(['bundle_item_id', 'variant_id'], 'bundle_item_variants_unique');
            $table->index('variant_id', 'bundle_item_variants_variant_index');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('bundle_has_choice')->default(false);
        });

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->string('bundle_choice', 120)->default('');
        });

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->unique(['cart_id', 'product_id', 'variant_key', 'bundle_choice'], 'cart_items_line_unique');
        });

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->dropUnique('cart_items_cart_product_variant_unique');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('bundle_choice', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('bundle_choice');
        });

        // Lines with a choice cannot exist under the old (cart, product, variant) key.
        DB::table('cart_items')->where('bundle_choice', '!=', '')->delete();

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->unique(['cart_id', 'product_id', 'variant_key'], 'cart_items_cart_product_variant_unique');
        });

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->dropUnique('cart_items_line_unique');
        });

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->dropColumn('bundle_choice');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('bundle_has_choice');
        });

        Schema::dropIfExists('bundle_item_variants');

        Schema::table('bundle_items', function (Blueprint $table): void {
            $table->dropColumn('choice');
        });
    }
};
