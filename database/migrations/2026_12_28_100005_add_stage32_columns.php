<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WD-02, WD-03, WD-05, DZ-03, PP-11: weight and dimensions, structured address fields (NF-134). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->unsignedInteger('default_weight_g')->nullable();
            $table->unsignedInteger('default_length_mm')->nullable();
            $table->unsignedInteger('default_width_mm')->nullable();
            $table->unsignedInteger('default_height_mm')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('length_mm')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
        });

        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->string('region_code', 8)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('postal_code', 6)->nullable();
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->foreignId('last_pickup_point_id')->nullable()->constrained('pickup_points')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('last_pickup_point_id');
        });

        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->dropColumn(['region_code', 'city', 'postal_code']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn(['weight_g', 'length_mm', 'width_mm', 'height_mm']);
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->dropColumn(['default_weight_g', 'default_length_mm', 'default_width_mm', 'default_height_mm']);
        });

        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn(['weight_g', 'length_mm', 'width_mm', 'height_mm']);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['weight_g', 'length_mm', 'width_mm', 'height_mm']);
        });
    }
};
