<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Exceptions\InsufficientStockException;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalog\ProductDuplicator;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Stock\StockService;
use App\Services\Variants\VariantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

require_once __DIR__.'/../../Support/order_edit.php';

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->orders = app(OrderService::class);
});

/**
 * @return list<string> SQL statements that touch the journal
 */
function journalStatements(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    return array_values(array_filter(array_column($log, 'query'), fn (string $sql): bool => str_contains($sql, 'stock_movements')));
}

it('records a checkout of five positions in one INSERT with no read query (SJ-03)', function (): void {
    $products = collect(range(1, 5))->map(fn (): Product => sellable(['stock_qty' => 10]));
    $cart = cartWith(...$products->all());
    $order = null;

    $statements = journalStatements(function () use (&$order, $cart): void {
        $order = $this->orders->createFromCart($cart, checkoutData());
    });

    expect($statements)->toHaveCount(1)
        ->and($statements[0])->toStartWith('insert into');

    $rows = movements();
    expect($rows)->toHaveCount(5)
        ->and($rows->pluck('reason')->unique()->values()->all())->toBe([StockMovementReason::OrderCreated])
        ->and($rows[0]->actor)->toBe(StatusChangeSource::Customer)
        ->and($rows[0]->user_id)->toBeNull()
        ->and($rows[0]->source_type)->toBe(StockDocumentType::Order)
        ->and($rows[0]->source_id)->toBe($order->id)
        ->and($rows[0]->source_number)->toBe($order->number)
        ->and([$rows[0]->stock_before, $rows[0]->stock_after, $rows[0]->stock_delta, $rows[0]->reserved_delta])->toBe([10, 9, -1, 0])
        ->and($rows[0]->sku)->toBe($products[0]->sku);
});

it('leaves no row when the stock is short and none for a repeated operation', function (): void {
    $product = sellable(['stock_qty' => 1]);
    $order = editableOrder([[$product, 1]]);
    expect(movements($product))->toHaveCount(1);

    app(StockService::class)->deductForOrder($order->fresh());
    expect(movements($product))->toHaveCount(1);

    expect(fn () => editableOrder([[$product->fresh(), 5]]))->toThrow(InsufficientStockException::class)
        ->and(movements($product))->toHaveCount(1);
});

it('rolls the journal back with the transaction of the operation', function (): void {
    $product = sellable(['stock_qty' => 5]);

    try {
        DB::transaction(function () use ($product): void {
            app(StockService::class)->setStock($product, 3);

            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }

    expect(movements($product))->toBeEmpty();
});

it('records cancellation by a staff member with the source of the action', function (): void {
    $manager = User::factory()->manager()->create();
    $product = sellable(['stock_qty' => 10]);
    $order = editableOrder([[$product, 2]]);

    $this->orders->changeStatus($order, OrderStatus::Cancelled, $manager, source: StatusChangeSource::Telegram);

    $row = movements($product)->last();
    expect($row->reason)->toBe(StockMovementReason::OrderCancelled)
        ->and($row->user_id)->toBe($manager->id)
        ->and($row->actor)->toBe(StatusChangeSource::Telegram)
        ->and($row->stock_delta)->toBe(2)
        ->and($row->source_number)->toBe($order->number);
    assertJournalContinuous($product);
});

it('tells a cancelled, an expired and a picked up reservation apart (SJ-07)', function (): void {
    $product = sellable(['stock_qty' => 10]);
    $cancelled = editableOrder([[$product, 1]], OrderType::Reservation);
    $expired = editableOrder([[$product->fresh(), 2]], OrderType::Reservation, ['reserved_until' => now()->subHour()]);
    $picked = editableOrder([[$product->fresh(), 3]], OrderType::Reservation);

    $this->orders->changeStatus($cancelled, OrderStatus::Cancelled, User::factory()->admin()->create());
    $this->orders->expireReservations();
    $this->orders->changeStatus($picked, OrderStatus::Reserved);
    $this->orders->changeStatus($picked->fresh(), OrderStatus::Completed);

    expect(movements($product)->pluck('reason')->map->value->all())->toBe([
        'reservation_held', 'reservation_held', 'reservation_held',
        'reservation_released', 'reservation_expired', 'reservation_completed',
    ]);

    $expiry = movements($product)->firstWhere('reason', StockMovementReason::ReservationExpired);
    expect($expiry->actor)->toBe(StatusChangeSource::System)
        ->and($expiry->user_id)->toBeNull()
        ->and([$expiry->stock_delta, $expiry->reserved_delta])->toBe([0, -2]);

    $done = movements($product)->last();
    expect([$done->stock_delta, $done->reserved_delta])->toBe([-3, -3]);
    assertJournalContinuous($product);
});

it('journals a deletion as a deletion, not as a cancellation', function (OrderType $type): void {
    $product = sellable(['stock_qty' => 10]);
    $order = editableOrder([[$product, 2]], $type);
    $admin = User::factory()->admin()->create();

    $this->orders->delete($order, $admin);

    expect(movements($product)->last()->reason)->toBe(StockMovementReason::OrderDeleted)
        ->and(movements($product)->last()->user_id)->toBe($admin->id)
        ->and(movements($product))->toHaveCount(2);
    assertJournalContinuous($product);
})->with([OrderType::Order, OrderType::Reservation]);

it('records an edit of the items as an edit and a new manual order as a creation', function (): void {
    $admin = User::factory()->admin()->create();
    $product = sellable(['stock_qty' => 10]);
    $other = sellable(['stock_qty' => 10]);
    $order = editableOrder([[$product, 1]]);

    saveEdit($order, addItem(withQty($order, $product, 3), $other, 2), $admin);

    $edits = movements()->where('reason', StockMovementReason::OrderEdited);
    expect($edits)->toHaveCount(2)
        ->and($edits->pluck('user_id')->unique()->values()->all())->toBe([$admin->id])
        ->and($edits->first()->source_number)->toBe($order->number);

    saveEdit($order->fresh(), withQty($order->fresh(), $product, 1), $admin);
    assertJournalContinuous($product);

    manualOrders();
    $manual = null;
    $statements = journalStatements(function () use (&$manual, $product, $admin): void {
        $manual = app(OrderEditor::class)->createManual(manualData([manualItem($product->fresh(), 2)]), $admin);
    });

    $row = movements($product)->last();
    expect($statements)->toHaveCount(1)
        ->and($row->reason)->toBe(StockMovementReason::OrderCreated)
        ->and($row->source_number)->toBe($manual->number)
        ->and($row->source_number)->not->toBeNull()
        ->and($row->user_id)->toBe($admin->id);
});

it('records variant rows only, with the label, and none for the card aggregate (SJ-06)', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    $order = variantOrder(OrderType::Order, $card, $variant, 2);
    $order->items->first()->forceFill(['variant_label' => 'Размер: S'])->save();

    app(StockService::class)->deductForOrder($order->fresh());

    expect(movements())->toHaveCount(1);
    $row = movements()->first();
    expect($row->variant_id)->toBe($variant->id)
        ->and($row->product_id)->toBe($card->id)
        ->and($row->variant_label)->toBe('Размер: S')
        ->and($row->sku)->toBe($variant->sku);

    // A manual operation looks the label up.
    app(StockService::class)->setStock($variant->fresh(), 9);
    expect(movements()->last()->variant_label)->toBe('Размер: S')
        ->and(movements()->last()->reason)->toBe(StockMovementReason::Manual);
    assertJournalContinuous($card, $variant);
});

it('keeps the chain of the card when variants are switched on and off (SJ-06)', function (): void {
    $size = optionWith('Размер', ['S']);
    $product = sellable(['stock_qty' => 7]);
    $variants = app(VariantService::class);

    $variants->enable($product, [$size->id]);
    $enabled = movements($product)->whereNull('variant_id');
    expect($enabled)->toHaveCount(1)
        ->and([$enabled->first()->reason, $enabled->first()->stock_before, $enabled->first()->stock_after])
        ->toBe([StockMovementReason::VariantsChanged, 7, 0]);

    $variant = $variants->create($product->fresh(), ['values' => [$size->values[0]->id], 'sku' => 'VAR-1', 'stock_qty' => 4]);
    expect(movements(variant: $variant)->last()->reason)->toBe(StockMovementReason::Initial);
    $variants->bulkSetStock([$variant->id], 6);
    expect(movements(variant: $variant)->last()->reason)->toBe(StockMovementReason::Bulk);

    $variants->disable($product->fresh());

    $card = StockMovement::query()->where('product_id', $product->id)->where('sku', $product->sku)->orderBy('id')->get();
    expect($card)->toHaveCount(2)
        ->and([$card[1]->stock_before, $card[1]->stock_after])->toBe([0, 6])
        ->and($product->fresh()->stock_qty)->toBe(6);
    // The rows of the deleted variant stay, without the id.
    expect(movements($product)->where('sku', 'VAR-1')->pluck('variant_id')->filter()->all())->toBe([]);
});

it('journals the zeroed stock of copied variants as creation', function (): void {
    $size = optionWith('Размер', ['S']);
    $card = variantCard(['sku' => 'CARD-1'], $size);
    variantOf($card, [$size->values[0]], ['stock_qty' => 7]);

    $copy = app(ProductDuplicator::class)->duplicate($card);

    expect(movements($copy))->toHaveCount(1)
        ->and(movements($copy)->first()->reason)->toBe(StockMovementReason::Initial)
        ->and([movements($copy)->first()->stock_before, movements($copy)->first()->stock_after])->toBe([null, 0]);
});

it('journals an import row only for a changed stock, with the import and its starter (SJ-04)', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $category = sellable()->category;
    $same = sellable(['sku' => 'SAME-1', 'stock_qty' => 5]);
    $changed = sellable(['sku' => 'CHG-1', 'stock_qty' => 5]);
    $user = User::factory()->admin()->create();

    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Название', 'Категория', 'Цена', 'Остаток'],
        ['SAME-1', $same->name, $category->name, '1000', 5],
        ['CHG-1', $changed->name, $category->name, '1000', 12],
        ['NEW-1', 'Новый товар', $category->name, '100', 3],
    ]), ['user_id' => $user->id]));

    $rows = movements()->where('reason', StockMovementReason::Import)->keyBy('sku');
    expect($rows->keys()->sort()->values()->all())->toBe(['CHG-1', 'NEW-1'])
        ->and($rows['CHG-1']->source_type)->toBe(StockDocumentType::Import)
        ->and($rows['CHG-1']->source_id)->toBe($import->id)
        ->and($rows['CHG-1']->user_id)->toBe($user->id)
        ->and([$rows['CHG-1']->stock_before, $rows['CHG-1']->stock_after])->toBe([5, 12])
        ->and(movements())->toHaveCount(2);
});

it('writes the journal whatever the switches say (SJ-01)', function (): void {
    sales(['stock_tracking' => false]);
    $product = sellable(['stock_qty' => 10]);

    app(StockService::class)->setStock($product, null);
    app(StockService::class)->setStock($product->fresh(), 4);

    expect(movements($product)->map(fn (StockMovement $m): array => [$m->stock_before, $m->stock_after, $m->stock_delta])->all())
        ->toBe([[10, null, 0], [null, 4, 0]]);
    // Order operations do nothing while tracking is off.
    $order = variantOrder(OrderType::Order, $product, null, 1);
    app(StockService::class)->deductForOrder($order);
    expect(movements($product))->toHaveCount(2);
});

it('keeps the chain through a mixed sequence', function (): void {
    $admin = User::factory()->admin()->create();
    $product = sellable(['stock_qty' => 20]);
    $stock = app(StockService::class);

    $order = editableOrder([[$product, 3]]);
    $held = editableOrder([[$product->fresh(), 2]], OrderType::Reservation);
    $stock->setStock($product->fresh(), 30);
    $stock->adjust($product->fresh(), -5);
    saveEdit($order, withQty($order, $product, 1), $admin);
    $this->orders->changeStatus($held, OrderStatus::Cancelled, $admin);
    $this->orders->changeStatus($order->fresh(), OrderStatus::Cancelled, $admin);

    assertJournalContinuous($product);
    expect(Order::query()->count())->toBe(2)->and(movements($product))->toHaveCount(7);
});

it('takes the signed-in staff member when the caller names nobody (SJ-05)', function (): void {
    $product = sellable(['stock_qty' => 3]);
    $admin = User::factory()->admin()->create();

    app(StockService::class)->setStock($product, 4);
    $this->actingAs($admin);
    app(StockService::class)->setStock($product->fresh(), 5);

    expect(movements($product)->pluck('user_id')->all())->toBe([null, $admin->id])
        ->and(movements($product)->pluck('actor')->all())->toBe([StatusChangeSource::System, StatusChangeSource::Admin]);
});

it('keeps the history of a deleted product', function (): void {
    $product = sellable(['stock_qty' => 3]);
    app(StockService::class)->setStock($product, 4);

    DB::table('products')->where('id', $product->id)->delete();

    expect(StockMovement::query()->first()->product_id)->toBeNull()
        ->and(StockMovement::query()->first()->sku)->toBe($product->sku);
});

it('counts the goods once: a variants switch moves none on the card (SJ-02, SJ-06)', function (): void {
    $size = optionWith('Размер', ['S']);
    $product = sellable(['stock_qty' => 7]);
    $variants = app(VariantService::class);

    $variants->enable($product, [$size->id]);
    $variants->create($product->fresh(), ['values' => [$size->values[0]->id], 'sku' => 'ONE-S', 'stock_qty' => 9]);
    $variants->disable($product->fresh());

    $card = movements($product)->where('is_variant_row', false)->values();
    expect($card->map(fn (StockMovement $m): array => [$m->stock_before, $m->stock_after, $m->stock_delta])->all())
        ->toBe([[7, 0, 0], [0, 9, 0]])
        // Rows of the deleted variant keep saying that they were variant rows.
        ->and(movements($product)->where('is_variant_row', true))->toHaveCount(1)
        ->and(movements($product)->where('is_variant_row', true)->pluck('variant_id')->filter()->all())->toBe([]);
});

it('takes the last card row, not the row of a deleted variant, when variants are switched off (SJ-06)', function (): void {
    $size = optionWith('Размер', ['S']);
    $product = sellable(['stock_qty' => 3]);
    $variants = app(VariantService::class);
    $variants->enable($product, [$size->id]);
    $variant = $variants->create($product->fresh(), ['values' => [$size->values[0]->id], 'sku' => 'GONE-1', 'stock_qty' => 5]);
    $variant->forceDelete();
    DB::table('stock_movements')->where('sku', 'GONE-1')->update(['variant_id' => null]);

    $variants->disable($product->fresh());

    $card = movements($product)->where('is_variant_row', false)->values();
    expect($card->last()->stock_before)->toBe($card[0]->stock_after);
});

/**
 * @return int reads of the variant label tables
 */
function labelReads(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return count(array_filter($log, fn (string $sql): bool => (str_starts_with($sql, 'select') && str_contains($sql, 'product_variant_values'))));
}

it('needs no label read where the operation knows the label (SJ-03)', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    $variants = app(VariantService::class);
    $admin = User::factory()->admin()->create();
    $first = $second = null;

    expect(labelReads(function () use (&$first, $variants, $card, $size): void {
        $first = $variants->create($card, ['values' => [$size->values[0]->id], 'sku' => 'L-S', 'stock_qty' => 5]);
    }))->toBe(0)
        ->and(movements(variant: $first)->first()->variant_label)->toBe('Размер: S');

    $second = variantOf($card->fresh(), [$size->values[1]], ['stock_qty' => 5]);

    expect(labelReads(fn () => $variants->bulkSetStock([$first->id, $second->id], 8)))->toBe(1)
        ->and(movements(variant: $second)->last()->variant_label)->toBe('Размер: M')
        // One manual change of an existing variant reads its label.
        ->and(labelReads(fn () => $variants->update($first->fresh(), ['stock_qty' => 2])))->toBe(1);

    // A new position in the editor: as many label reads as without any journal row (stock tracking off).
    manualOrders();
    $manualOrder = fn (): int => labelReads(fn () => app(OrderEditor::class)->createManual(manualData([manualItem($second->fresh(), 1)]), $admin));
    sales(['stock_tracking' => false]);
    $without = $manualOrder();
    sales(['stock_tracking' => true]);
    $with = $manualOrder();

    expect(movements(variant: $second)->last()->reason)->toBe(StockMovementReason::OrderCreated)
        ->and(movements(variant: $second)->last()->variant_label)->toBe('Размер: M')
        ->and($with)->toBe($without);
});

it('marks what the demo data writes (NF-114)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true, '--limit' => 12])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true, '--limit' => 12])->assertSuccessful();

    expect(StockMovement::query()->count())->toBeGreaterThan(0)
        ->and(StockMovement::query()->where(fn ($q) => $q->whereNull('comment')->orWhere('comment', '!=', 'demo'))->count())->toBe(0);
});
