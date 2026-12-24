<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Jobs\BuildStocktakeSnapshot;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakeService;
use App\Services\Warehouse\StocktakeSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->admin = User::factory()->admin()->create();
    stocktaking();
});

it('numbers documents and keeps a single open stocktake (IV-01, IV-02)', function (): void {
    sellable();
    $first = startStocktake($this->admin);

    expect($first->number)->toBe('ИН-000001')->and($first->status)->toBe(StocktakeStatus::Draft);
    expect(fn () => startStocktake($this->admin))->toThrow(StocktakeException::class, __('stocktaking.errors.open_exists'));

    app(StocktakeService::class)->delete($first, $this->admin);

    // A number is never given twice, even after a deletion.
    expect(startStocktake($this->admin)->number)->toBe('ИН-000002');
});

it('takes tracked units of the whole catalog, active or not, without deleted or untracked ones (IV-03, IV-04)', function (): void {
    $plain = sellable(['stock_qty' => 7]);
    $inactive = sellable(['is_active' => false, 'stock_qty' => 0]);
    sellable(['stock_qty' => null]);
    sellable()->delete();
    $size = optionWith('Размер', ['S', 'M', 'L']);
    $card = variantCard([], $size);
    $s = variantOf($card, [$size->values[0]], ['stock_qty' => 3]);
    variantOf($card, [$size->values[1]], ['stock_qty' => null]);
    variantOf($card, [$size->values[2]])->delete();

    $stocktake = startStocktake($this->admin);
    $lines = $stocktake->items()->orderBy('id')->get();

    expect($lines->pluck('product_id')->all())->toBe([$plain->id, $inactive->id, $card->id])
        ->and($lines->pluck('variant_id')->all())->toBe([null, null, $s->id])
        ->and($lines->pluck('book_qty')->all())->toBe([7, 0, 3])
        ->and($stocktake->lines_total)->toBe(3)
        ->and($lines->last()->variant_label)->toContain('S')
        ->and($stocktake->snapshot_at)->not->toBeNull();
});

it('limits a categories scope to them and their children (IV-02)', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);
    $other = Category::factory()->create();
    $a = Product::factory()->inCategory($parent)->create(['stock_qty' => 1]);
    $b = Product::factory()->inCategory($child)->create(['stock_qty' => 2]);
    Product::factory()->inCategory($other)->create(['stock_qty' => 3]);

    $stocktake = startStocktake($this->admin, ['scope' => StocktakeScope::Categories->value, 'category_ids' => [$parent->id]]);

    expect($stocktake->items()->orderBy('id')->pluck('product_id')->all())->toBe([$a->id, $b->id]);
});

it('expects what unshipped orders still hold on the shelf and ignores reservations (IV-05)', function (): void {
    $product = sellable(['stock_qty' => 20]);
    takingOrder($product, 1, OrderStatus::New);
    takingOrder($product, 2, OrderStatus::Confirmed);
    takingOrder($product, 3, OrderStatus::Ready);
    takingOrder($product, 4, OrderStatus::Shipped);
    takingOrder($product, 1, OrderStatus::Reserved, type: OrderType::Reservation);
    takingOrder($product, 1, OrderStatus::New)->delete();

    $line = startStocktake($this->admin)->items()->first();

    expect([$line->book_qty, $line->in_orders_qty])->toBe([$product->fresh()->stock_qty, 6]);
});

it('expects the book stock only when unshipped orders are excluded (IV-05)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    takingOrder($product, 2);

    $line = startStocktake($this->admin, ['include_open_orders' => false])->items()->first();

    expect([$line->book_qty, $line->in_orders_qty])->toBe([3, 0]);
});

it('reads the figures of a line again and clears its count (IV-04)', function (): void {
    $product = sellable(['stock_qty' => 9]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 9, $this->admin);
    takingOrder($product, 2, OrderStatus::Shipped);

    $line = stocktakeLine($stocktake, $product);
    app(StocktakeService::class)->refreshBook($stocktake, $this->admin, $line->id);
    $line->refresh();

    expect([$line->book_qty, $line->counted_qty])->toBe([7, null])
        ->and($line->journal_mark)->toBe((int) DB::table('stock_movements')->max('id'))
        ->and($stocktake->fresh()->lines_counted)->toBe(0);
});

it('takes a large snapshot by a chain of jobs that stays under 40 s each (IV-04, NF-108)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    $now = now();
    $rows = [];

    for ($i = 1; $i <= 5200; $i++) {
        $rows[] = ['category_id' => $category->id, 'sku' => 'B-'.$i, 'name' => 'Товар '.$i, 'slug' => 'b-'.$i, 'base_price' => '10.00', 'final_price' => '10.00', 'stock_qty' => 1, 'search_text' => '', 'created_at' => $now, 'updated_at' => $now];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('products')->insert($chunk);
    }

    $stocktake = startStocktake($this->admin);

    expect($stocktake->status)->toBe(StocktakeStatus::Loading)->and($stocktake->items()->count())->toBe(0);
    Queue::assertPushed(BuildStocktakeSnapshot::class);

    $started = microtime(true);
    (new BuildStocktakeSnapshot($stocktake->id))->handle(app(StocktakeSnapshot::class));

    expect(microtime(true) - $started)->toBeLessThan(40)
        ->and($stocktake->fresh()->status)->toBe(StocktakeStatus::Draft)
        ->and($stocktake->fresh()->lines_total)->toBe(5200);
});

it('refuses an empty category selection and a scope with nothing to count (IV-02)', function (): void {
    expect(fn () => startStocktake($this->admin, ['scope' => 'categories']))->toThrow(StocktakeException::class)
        ->and(fn () => startStocktake($this->admin))->toThrow(StocktakeException::class)
        ->and(Stocktake::query()->count())->toBe(0);
});
