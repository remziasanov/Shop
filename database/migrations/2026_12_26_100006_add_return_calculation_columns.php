<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RT-10, RT-15: `order_return_items.calc_amount` is the calculated (not the possibly reduced) amount of a line, which the
 * last unit of a position is measured against; `report_daily_sales.returns_restock_qty` is the «на склад» part of the
 * returned units of the «по причинам» cut (the written off part is the rest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_return_items', function (Blueprint $table): void {
            $table->decimal('calc_amount', 12, 2)->default(0);
        });
        Schema::table('report_daily_sales', function (Blueprint $table): void {
            $table->unsignedInteger('returns_restock_qty')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('report_daily_sales', function (Blueprint $table): void {
            $table->dropColumn('returns_restock_qty');
        });
        Schema::table('order_return_items', function (Blueprint $table): void {
            $table->dropColumn('calc_amount');
        });
    }
};
