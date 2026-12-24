<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Exceptions\StockOperationException;
use App\Models\Product;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockDelta;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/order_edit.php';

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->stock = app(StockService::class);
});

function line(Product $product, int $qty): StockQuantity
{
    return new StockQuantity($product->id, null, $qty);
}

it('corrects the stock read under lock, not the figure the caller saw (SJ-11)', function (): void {
    $product = sellable(['stock_qty' => 10]);
    $stale = $product->fresh();
    $this->stock->setStock($product, 6);

    expect($this->stock->adjust($stale, -2, context: (new StockContext)->withComment('Брак')))->toBe(4)
        ->and($product->fresh()->stock_qty)->toBe(4)
        ->and(movements($product)->last()->reason)->toBe(StockMovementReason::Adjustment)
        ->and(movements($product)->last()->comment)->toBe('Брак');

    expect($this->stock->adjust($product->fresh(), 12, relative: false))->toBe(12);
    assertJournalContinuous($product);
});

it('refuses a correction below zero, of an untracked unit and of a card with variants', function (): void {
    $product = sellable(['stock_qty' => 3]);
    expect(fn () => $this->stock->adjust($product, -100))->toThrow(StockOperationException::class, '3')
        ->and(movements($product))->toBeEmpty();

    expect(fn () => $this->stock->adjust(sellable(['stock_qty' => null]), 1))->toThrow(StockOperationException::class);

    $size = optionWith('Размер', ['S']);
    $card = variantCard(['stock_qty' => 1], $size);
    expect(fn () => $this->stock->adjust($card, 1))->toThrow(StockOperationException::class);
});

it('receives goods into tracked units and starts tracking only when asked (RC-06)', function (): void {
    $tracked = sellable(['stock_qty' => 2]);
    $untracked = sellable(['stock_qty' => null]);
    $context = (new StockContext)->withDocument(StockDocumentType::Receipt, 1, 'ПР-000001');

    $results = $this->stock->receive([line($tracked, 5), line($untracked, 4)], $context);

    expect([$results[0]->applied, $results[0]->stockBefore, $results[0]->stockAfter])->toBe([5, 2, 7])
        ->and($results[1]->applied)->toBe(0)
        ->and($untracked->fresh()->stock_qty)->toBeNull()
        ->and(movements())->toHaveCount(1)
        ->and(movements()->first()->reason)->toBe(StockMovementReason::Receiving)
        ->and(movements()->first()->source_number)->toBe('ПР-000001');

    $this->stock->receive([line($untracked, 4)], startTracking: true);
    expect($untracked->fresh()->stock_qty)->toBe(4);
});

it('writes one INSERT for a whole document and rolls variant cards up', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    $a = variantOf($card, [$size->values[0]], ['stock_qty' => 1]);
    $b = variantOf($card, [$size->values[1]], ['stock_qty' => 2]);
    $product = sellable(['stock_qty' => 3]);

    DB::enableQueryLog();
    $this->stock->receive([new StockQuantity($card->id, $a->id, 1), new StockQuantity($card->id, $b->id, 1), line($product, 1)]);
    $inserts = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'insert into "stock_movements"') || str_contains($sql, 'insert into `stock_movements`'));
    DB::disableQueryLog();

    expect($inserts)->toHaveCount(1)
        ->and($card->fresh()->stock_qty)->toBe(5)
        ->and(movements())->toHaveCount(3);
});

it('does not add stock to a deleted product or to a card with variants', function (): void {
    $deleted = sellable(['stock_qty' => 2]);
    $deleted->delete();
    $size = optionWith('Размер', ['S']);
    $card = variantCard(['stock_qty' => 0], $size);

    $results = $this->stock->receive([line($deleted, 5), line($card, 5)], StockContext::because(StockMovementReason::CustomerReturn));

    expect(array_column($results, 'applied'))->toBe([0, 0])
        ->and(Product::withTrashed()->find($deleted->id)->stock_qty)->toBe(2)
        ->and(movements())->toBeEmpty();
});

it('withdraws all or nothing against the available stock (RC-08)', function (): void {
    $a = sellable(['stock_qty' => 5]);
    $b = sellable(['stock_qty' => 5]);
    editableOrder([[$b, 3]], OrderType::Reservation);
    $untracked = sellable(['stock_qty' => null]);
    $before = movements()->count();

    try {
        $this->stock->withdraw([line($a, 4), line($b, 4)]);
        $this->fail('expected a refusal');
    } catch (StockOperationException $e) {
        expect($e->shortages)->toBe([$b->name => 2]);
    }

    expect($a->fresh()->stock_qty)->toBe(5)->and(movements())->toHaveCount($before);

    $results = $this->stock->withdraw([line($a, 4), line($b, 1), line($b, 1), line($untracked, 2)]);
    expect(array_column($results, 'applied'))->toBe([4, 1, 1, 0])
        ->and($a->fresh()->stock_qty)->toBe(1)
        ->and($b->fresh()->stock_qty)->toBe(3)
        ->and(movements($a)->last()->reason)->toBe(StockMovementReason::ReceivingCancelled);
});

it('applies stocktake differences, never below zero, and reports the held quantity (IV-09)', function (): void {
    $a = sellable(['stock_qty' => 5]);
    $b = sellable(['stock_qty' => 5]);
    $untracked = sellable(['stock_qty' => null]);
    editableOrder([[$b, 3]], OrderType::Reservation);

    $results = $this->stock->applyDeltas([
        new StockDelta($a->id, null, -9),
        new StockDelta($b->id, null, -4),
        new StockDelta($untracked->id, null, 3),
    ]);

    expect(array_column($results, 'applied'))->toBe([-5, -4, 0])
        ->and($results[1]->reservedExceedsStock())->toBeTrue()
        ->and($results[0]->reservedExceedsStock())->toBeFalse()
        ->and(movements($a)->last()->reason)->toBe(StockMovementReason::Stocktaking);
    assertJournalContinuous($a);
});

it('rejects a negative quantity', function (): void {
    expect(fn () => $this->stock->receive([line(sellable(), -1)]))->toThrow(InvalidArgumentException::class);
});

it('counts the goods of a receipt that starts tracking (SJ-02)', function (): void {
    $product = sellable(['stock_qty' => null]);

    $this->stock->receive([line($product, 4)], startTracking: true);

    expect([movements($product)->first()->stock_before, movements($product)->first()->stock_after, movements($product)->first()->stock_delta])
        ->toBe([null, 4, 4]);

    // Switching tracking on by hand moves no goods.
    $other = sellable(['stock_qty' => null]);
    $this->stock->setStock($other, 4);
    expect(movements($other)->first()->stock_delta)->toBe(0);
});
