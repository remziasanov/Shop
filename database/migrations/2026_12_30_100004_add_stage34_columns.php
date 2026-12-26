<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-155: the other stage 34 columns; every new column has a default or allows null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('points_discount', 12, 2)->default(0);
        });

        Schema::table('order_returns', function (Blueprint $table): void {
            $table->decimal('certificate_refund', 12, 2)->default(0);
            $table->unsignedInteger('points_restored')->default(0);
            $table->unsignedInteger('points_revoked')->default(0);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->foreignId('gift_certificate_id')->nullable()->constrained('gift_certificates')->nullOnDelete();
            $table->unsignedInteger('points_to_spend')->nullable();
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->string('referral_code', 12)->nullable()->unique('customers_referral_code_unique');
            $table->boolean('loyalty_notices')->default(true);
        });

        Schema::table('customer_groups', function (Blueprint $table): void {
            $table->decimal('loyalty_multiplier', 4, 2)->default(1);
        });

        Schema::table('report_daily_sales', function (Blueprint $table): void {
            $table->decimal('certificate_total', 12, 2)->default(0);
            $table->decimal('points_total', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('report_daily_sales', function (Blueprint $table): void {
            $table->dropColumn(['certificate_total', 'points_total']);
        });

        Schema::table('customer_groups', function (Blueprint $table): void {
            $table->dropColumn('loyalty_multiplier');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique('customers_referral_code_unique');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['referral_code', 'loyalty_notices']);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gift_certificate_id');
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn('points_to_spend');
        });

        Schema::table('order_returns', function (Blueprint $table): void {
            $table->dropColumn(['certificate_refund', 'points_restored', 'points_revoked']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('points_discount');
        });
    }
};
