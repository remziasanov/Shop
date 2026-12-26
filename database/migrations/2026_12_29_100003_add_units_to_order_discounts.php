<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** BT-11: the discounted units of a «Купите вместе» rule in an order («Пар продано»); null for the other kinds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_discounts', function (Blueprint $table): void {
            $table->unsignedInteger('units')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_discounts', function (Blueprint $table): void {
            $table->dropColumn('units');
        });
    }
};
