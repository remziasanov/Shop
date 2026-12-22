<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BS-10: a closed request whose message could not be delivered is told apart from a sent one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_subscriptions', function (Blueprint $table): void {
            $table->dateTime('failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('failed_at');
        });
    }
};
