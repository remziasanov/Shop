<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RP-07: back-off of a day whose recalculation keeps failing. An attempt is counted before the work starts, so a
 * crashed or timed out worker is counted too; a successful recalculation resets both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_days', function (Blueprint $table): void {
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->dateTime('retry_after')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('report_days', function (Blueprint $table): void {
            $table->dropColumn(['failed_attempts', 'retry_after']);
        });
    }
};
