<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NF-123 (SB-03, AC-03, SG-10, SG-11, ML-10): the columns of TZ section 41 on existing tables and the indexes its
 * queries need. Existing rows get the column defaults, no row is rewritten in PHP. Indexes are added only when the
 * same columns are not indexed yet; only the ones this migration named are dropped by `down()`.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: list<string>, 2: string}> table, columns, index name */
    private const INDEXES = [
        ['orders', ['updated_at', 'customer_id'], 'orders_updated_at_customer_id_index'],
        ['orders', ['customer_id', 'completed_at'], 'orders_customer_id_completed_at_index'],
        ['orders', ['completed_at', 'customer_id'], 'orders_completed_at_customer_id_index'],
        ['carts', ['customer_id', 'updated_at'], 'carts_customer_id_updated_at_index'],
        ['customers', ['marketing_email_at'], 'customers_marketing_email_at_index'],
        ['customers', ['marketing_telegram_at'], 'customers_marketing_telegram_at_index'],
        ['customers', ['marketing_email_failed_at'], 'customers_marketing_email_failed_at_index'],
    ];

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dateTime('marketing_email_at')->nullable();
            $table->dateTime('marketing_telegram_at')->nullable();
            $table->dateTime('marketing_email_failed_at')->nullable();
            $table->unsignedSmallInteger('marketing_email_failures')->default(0);
        });

        Schema::table('carts', function (Blueprint $table): void {
            $table->dateTime('abandoned_notified_at')->nullable();
        });

        Schema::table('promo_codes', function (Blueprint $table): void {
            $table->foreignId('segment_id')->nullable()->constrained('customer_segments')->restrictOnDelete();
            // A personal code never becomes a public one: it goes with its customer (redemptions restrict that).
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
        });

        Schema::table('promo_links', function (Blueprint $table): void {
            $table->boolean('is_system')->default(false);
            $table->foreignId('mailing_id')->nullable()->constrained('mailings')->nullOnDelete();
        });

        Schema::table('promo_code_batches', function (Blueprint $table): void {
            $table->boolean('is_system')->default(false);
        });

        foreach (self::INDEXES as [$table, $columns, $name]) {
            if (! Schema::hasIndex($table, $columns)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, , $name]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }

        Schema::table('promo_code_batches', fn (Blueprint $table) => $table->dropColumn('is_system'));
        Schema::table('promo_links', function (Blueprint $table): void {
            $table->dropForeign(['mailing_id']);
            $table->dropColumn(['is_system', 'mailing_id']);
        });
        Schema::table('promo_codes', function (Blueprint $table): void {
            $table->dropForeign(['segment_id']);
            $table->dropForeign(['customer_id']);
            $table->dropColumn(['segment_id', 'customer_id']);
        });
        Schema::table('carts', fn (Blueprint $table) => $table->dropColumn('abandoned_notified_at'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn([
            'marketing_email_at', 'marketing_telegram_at', 'marketing_email_failed_at', 'marketing_email_failures',
        ]));
    }
};
