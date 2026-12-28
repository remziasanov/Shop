<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (CO-02, NF-179, D-411): a company may outlive the customer who created it. `customer_id` («основной
 * руководитель») becomes nullable, the unique index becomes a plain one and the cascade becomes SET NULL.
 * The order matters for MySQL: an index a foreign key rests on cannot be dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->index('customer_id');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropUnique(['customer_id']);
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('customer_companies')->whereNull('customer_id')->exists()
            || DB::table('customer_companies')->select('customer_id')->groupBy('customer_id')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Cannot roll back stage 36: customer_companies has companies without a customer or several companies of one customer. Leave one company per customer (and remove the ownerless ones) first.');
        }

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable(false)->change();
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->unique('customer_id');
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->dropIndex(['customer_id']);
        });

        Schema::table('customer_companies', function (Blueprint $table): void {
            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
        });
    }
};
