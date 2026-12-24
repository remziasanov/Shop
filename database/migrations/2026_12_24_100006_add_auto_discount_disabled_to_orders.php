<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DS-19: a staff member switched the automatic discounts of the order off in the editor; the rules of the order stay in
 * `order_discounts` with a zero amount and are recalculated when they are switched on again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('auto_discount_disabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('auto_discount_disabled');
        });
    }
};
