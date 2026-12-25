<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TK-01, NF-128: every 10 minutes the tracking looks for open orders with a number typed by hand that were touched in
 * the last weeks. Without this index it reads every order still «Отправлен», which only grows where staff do not close
 * them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['type', 'status', 'updated_at'], 'orders_type_status_updated_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_type_status_updated_at_index');
        });
    }
};
