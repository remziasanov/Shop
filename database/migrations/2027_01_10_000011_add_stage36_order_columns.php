<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 36 (CR-02, CP-02, IX-08, API-08, NF-179): the columns of requests, their lines and the price history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('customer_company_id')->nullable()->constrained('customer_companies')->nullOnDelete();
            $table->foreignId('credit_account_id')->nullable()->constrained('credit_accounts')->nullOnDelete();
            $table->unsignedSmallInteger('credit_term_days')->nullable();
            $table->date('payment_due_at')->nullable();
            $table->dateTime('credit_reminded_at')->nullable();
            $table->dateTime('credit_overdue_notified_at')->nullable();
            $table->dateTime('exchange_exported_at')->nullable();

            $table->index('credit_account_id', 'orders_credit_account_index');
            $table->index(['customer_company_id', 'id']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->string('price_list_name')->nullable();
        });

        Schema::table('price_history', function (Blueprint $table): void {
            $table->foreignId('price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            $table->foreignId('api_token_id')->nullable()->constrained('api_tokens')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Rolled back first, so the refusal of 000007 comes before anything of the stage is dropped.
        if (DB::table('customer_companies')->whereNull('customer_id')->exists()
            || DB::table('customer_companies')->select('customer_id')->groupBy('customer_id')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Cannot roll back stage 36: customer_companies has companies without a customer or several companies of one customer. Leave one company per customer (and remove the ownerless ones) first.');
        }

        Schema::table('price_history', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('api_token_id');
        });

        Schema::table('price_history', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('price_list_id');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('price_list_id');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('price_list_name');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['customer_company_id']);
            $table->dropForeign(['credit_account_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['customer_company_id', 'id']);
            $table->dropIndex('orders_credit_account_index');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['customer_company_id', 'credit_account_id', 'credit_term_days', 'payment_due_at', 'credit_reminded_at', 'credit_overdue_notified_at', 'exchange_exported_at']);
        });
    }
};
