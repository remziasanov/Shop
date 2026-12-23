<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NF-86, DO-03, DO-07, PS-02, TR-04, RP-12: the order columns of TZ section 37. Existing rows get the column defaults
 * (`consent_source` = form, `payment_status` = unpaid), no row is rewritten in PHP.
 *
 * Adding a foreign key rebuilds the table on MySQL, and Laravel emits one ALTER TABLE per column, so on MySQL and
 * MariaDB the compiled statements are joined into a single ALTER: the table is rebuilt once. SQLite runs them as they are.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'manager_id', 'created_by_user_id', 'manual_source', 'consent_source', 'payment_status', 'paid_amount', 'paid_at',
        'shipping_carrier', 'shipping_carrier_name', 'tracking_number', 'tracking_url',
    ];

    public function up(): void
    {
        $this->alterOrders(function (Blueprint $table): void {
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('manual_source', 50)->nullable();
            $table->string('consent_source', 16)->default('form');
            $table->string('payment_status', 16)->default('unpaid');
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->dateTime('paid_at')->nullable();
            $table->string('shipping_carrier', 32)->nullable();
            $table->string('shipping_carrier_name', 60)->nullable();
            $table->string('tracking_number', 64)->nullable();
            $table->string('tracking_url', 500)->nullable();

            $table->index('created_at', 'orders_created_at_index');
            $table->index(['payment_status', 'created_at'], 'orders_payment_status_created_at_index');
            $table->index(['manager_id', 'created_at'], 'orders_manager_id_created_at_index');
            $table->index('tracking_number', 'orders_tracking_number_index');
            $table->foreign('manager_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $this->alterOrders(function (Blueprint $table): void {
            $table->dropForeign(['manager_id']);
            $table->dropForeign(['created_by_user_id']);
            $table->dropIndex('orders_created_at_index');
            $table->dropIndex('orders_payment_status_created_at_index');
            $table->dropIndex('orders_manager_id_created_at_index');
            $table->dropIndex('orders_tracking_number_index');
            $table->dropColumn(self::COLUMNS);
        });
    }

    private function alterOrders(Closure $definition): void
    {
        $connection = Schema::getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('orders', $definition);

            return;
        }

        $statements = (new Blueprint($connection, 'orders', $definition))->toSql();
        $prefix = 'alter table '.$connection->getSchemaGrammar()->wrapTable('orders').' ';
        $clauses = [];

        foreach ($statements as $statement) {
            if (str_starts_with($statement, $prefix)) {
                $clauses[] = substr($statement, strlen($prefix));
            } else {
                DB::statement($statement);
            }
        }

        DB::statement($prefix.implode(', ', $clauses));
    }
};
