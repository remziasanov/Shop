<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-155: the stage 34 columns of `orders` in one statement; existing rows take the defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('gift_certificate_id')->nullable()->index('orders_gift_certificate_index')
                ->constrained('gift_certificates')->restrictOnDelete();
            $table->decimal('certificate_amount', 12, 2)->default(0);
            $table->decimal('points_discount', 12, 2)->default(0);
            $table->unsignedInteger('points_held')->default(0);
            $table->unsignedInteger('points_accrued')->default(0);
            $table->dateTime('points_accrued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['gift_certificate_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_gift_certificate_index');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['gift_certificate_id', 'certificate_amount', 'points_discount', 'points_held', 'points_accrued', 'points_accrued_at']);
        });
    }
};
