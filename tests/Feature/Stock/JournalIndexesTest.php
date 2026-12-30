<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/*
 * SJ-12, SJ-13: the indexes a large journal needs for the last row of a card and for the filters by direction and
 * source of the action.
 */

it('indexes the journal for the card row and the filters (SJ-13)', function (): void {
    $indexes = collect(Schema::getIndexes('stock_movements'))->mapWithKeys(fn (array $index): array => [$index['name'] => $index['columns']]);

    expect($indexes['stock_movements_card_row_index'])->toBe(['product_id', 'is_variant_row', 'id'])
        ->and($indexes['stock_movements_actor_created_index'])->toBe(['actor', 'created_at'])
        ->and($indexes['stock_movements_period_index'])->toBe(['created_at', 'id', 'stock_delta'])
        // Covered by the period index.
        ->and($indexes->keys()->all())->not->toContain('stock_movements_created_at_id_index');
});

it('rolls the journal indexes back (NF-90)', function (): void {
    $migration = require database_path('migrations/2027_01_20_000001_add_stock_movement_indexes.php');
    $names = fn (): array => array_column(Schema::getIndexes('stock_movements'), 'name');

    $migration->down();
    expect($names())->toContain('stock_movements_created_at_id_index')->not->toContain('stock_movements_card_row_index', 'stock_movements_period_index');

    $migration->up();
    expect($names())->toContain('stock_movements_card_row_index', 'stock_movements_period_index')->not->toContain('stock_movements_created_at_id_index');
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');
