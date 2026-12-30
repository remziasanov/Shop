<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes of the stock journal for a large table (SJ-12, SJ-13): the last row of a card is found without reading the
 * rows of its variants, a filter by the source of the action has its own index, and the period index also holds
 * `stock_delta`, so the direction filter is checked without reading the rows that do not match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->index(['product_id', 'is_variant_row', 'id'], 'stock_movements_card_row_index');
            $table->index(['actor', 'created_at'], 'stock_movements_actor_created_index');
            $table->index(['created_at', 'id', 'stock_delta'], 'stock_movements_period_index');
        });

        // The new period index starts with the same columns.
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropIndex('stock_movements_created_at_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->index(['created_at', 'id'], 'stock_movements_created_at_id_index');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropIndex('stock_movements_card_row_index');
            $table->dropIndex('stock_movements_actor_created_index');
            $table->dropIndex('stock_movements_period_index');
        });
    }
};
