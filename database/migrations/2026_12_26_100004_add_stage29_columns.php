<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NF-112 (LS-02, RT-05, RT-07, RT-14): the columns of TZ section 40. Existing rows get the column defaults, no row is
 * rewritten in PHP.
 *
 * Laravel emits one ALTER TABLE per column, so on MySQL and MariaDB the statements of one table are joined into a
 * single ALTER: the large tables are changed once. SQLite runs them as they are.
 */
return new class extends Migration
{
    private const SALES = ['returns_count', 'returns_qty', 'returns_goods_total', 'returns_delivery_total', 'returns_costed_total', 'returns_cost_total'];

    private const PRODUCTS_REPORT = ['returns_qty', 'returns_goods_total', 'returns_costed_total', 'returns_cost_total'];

    public function up(): void
    {
        $this->alter('products', function (Blueprint $table): void {
            $table->unsignedInteger('low_stock_threshold')->nullable();
        });
        $this->alter('product_variants', function (Blueprint $table): void {
            $table->unsignedInteger('low_stock_threshold')->nullable();
        });
        $this->alter('orders', function (Blueprint $table): void {
            $table->string('return_state', 16)->default('none');
            $table->decimal('returned_amount', 12, 2)->default(0);
            $table->index(['return_state', 'created_at'], 'orders_return_state_created_at_index');
        });
        $this->alter('order_items', function (Blueprint $table): void {
            $table->unsignedInteger('returned_qty')->default(0);
        });
        $this->alter('report_daily_sales', function (Blueprint $table): void {
            $table->unsignedInteger('returns_count')->default(0);
            $table->unsignedInteger('returns_qty')->default(0);

            foreach (array_slice(self::SALES, 2) as $column) {
                $table->decimal($column, 12, 2)->default(0);
            }
        });
        $this->alter('report_daily_products', function (Blueprint $table): void {
            $table->unsignedInteger('returns_qty')->default(0);

            foreach (array_slice(self::PRODUCTS_REPORT, 1) as $column) {
                $table->decimal($column, 12, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        $this->alter('report_daily_products', fn (Blueprint $table) => $table->dropColumn(self::PRODUCTS_REPORT));
        $this->alter('report_daily_sales', fn (Blueprint $table) => $table->dropColumn(self::SALES));
        $this->alter('order_items', fn (Blueprint $table) => $table->dropColumn('returned_qty'));
        $this->alter('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_return_state_created_at_index');
            $table->dropColumn(['return_state', 'returned_amount']);
        });
        $this->alter('product_variants', fn (Blueprint $table) => $table->dropColumn('low_stock_threshold'));
        $this->alter('products', fn (Blueprint $table) => $table->dropColumn('low_stock_threshold'));
    }

    private function alter(string $name, Closure $definition): void
    {
        $connection = Schema::getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table($name, $definition);

            return;
        }

        $statements = (new Blueprint($connection, $name, $definition))->toSql();
        $prefix = 'alter table '.$connection->getSchemaGrammar()->wrapTable($name).' ';
        $clauses = [];

        foreach ($statements as $statement) {
            if (str_starts_with($statement, $prefix)) {
                $clauses[] = substr($statement, strlen($prefix));
            } else {
                DB::statement($statement);
            }
        }

        if ($clauses !== []) {
            DB::statement($prefix.implode(', ', $clauses));
        }
    }
};
