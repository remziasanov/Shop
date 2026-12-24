<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NF-94, RV-26, RV-31, DS-18: the order columns of TZ section 38. Existing rows get the column defaults, no row is
 * rewritten in PHP.
 *
 * Laravel emits one ALTER TABLE per column, so on MySQL and MariaDB the compiled statements are joined into a single
 * ALTER: the table is changed once. SQLite runs them as they are.
 */
return new class extends Migration
{
    private const COLUMNS = ['auto_discount', 'completed_at', 'review_request_allowed', 'review_request_sent_at'];

    public function up(): void
    {
        $this->alterOrders(function (Blueprint $table): void {
            $table->decimal('auto_discount', 12, 2)->default(0);
            $table->dateTime('completed_at')->nullable();
            $table->boolean('review_request_allowed')->default(false);
            $table->dateTime('review_request_sent_at')->nullable();

            // RV-28: the hourly selection of requests to remind about.
            $table->index(['review_request_sent_at', 'completed_at'], 'orders_review_request_completed_at_index');
        });
    }

    public function down(): void
    {
        $this->alterOrders(function (Blueprint $table): void {
            $table->dropIndex('orders_review_request_completed_at_index');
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
