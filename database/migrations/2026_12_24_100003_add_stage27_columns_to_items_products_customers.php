<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-94, RV-15, RV-27, DS-18: the share of the automatic discounts of an order line, the rating of a product (sum and
 * number of published reviews) and the choice of a customer about review reminders (null = not chosen).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('auto_discount', 12, 2)->default(0);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('reviews_count')->default(0);
            $table->unsignedInteger('rating_sum')->default(0);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->boolean('review_requests')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('auto_discount');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['reviews_count', 'rating_sum']);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn('review_requests');
        });
    }
};
