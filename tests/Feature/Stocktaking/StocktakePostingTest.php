<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Enums\StocktakeStatus;
use App\Filament\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Resources\Stocktakes\Pages\StocktakeDiscrepancies;
use App\Filament\Resources\Stocktakes\Pages\ViewStocktake;
use App\Jobs\PostStocktakeChunk;
use App\Models\AdminAuditEntry;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Warehouse\StocktakeException;
use App\Services\Warehouse\StocktakePoster;
use App\Services\Warehouse\StocktakeReport;
use App\Services\Warehouse\StocktakeService;
use App\Services\Warehouse\StocktakeSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->admin = User::factory()->admin()->create();
    stocktaking();
});

it('posts the difference, not the count, and keeps the sales made meanwhile (IV-09)', function (): void {
    $product = sellable(['stock_qty' => 10]);
    $other = sellable(['stock_qty' => 4]);
    takingOrder($product, 2);
    $stocktake = startStocktake($this->admin);
    // Expected 8 + 2 in orders; the shelf has 9: one piece is missing.
    count_($stocktake, $product, 9, $this->admin);
    count_($stocktake, $other, 6, $this->admin);

    // Between the count and the posting: a sale and a cancellation.
    $sale = takingOrder($product, 3, OrderStatus::Shipped);
    app(OrderService::class)->changeStatus(takingOrder($product, 1), OrderStatus::Cancelled, $this->admin);

    $before = $product->fresh()->stock_qty;
    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($product->fresh()->stock_qty)->toBe($before - 1)
        ->and($other->fresh()->stock_qty)->toBe(6)
        ->and(stocktakeLine($stocktake, $product)->posted_delta)->toBe(-1)
        ->and($stocktake->fresh()->status)->toBe(StocktakeStatus::Posted)
        ->and($sale->fresh())->not->toBeNull();

    $row = movements($product)->last();

    expect($row->reason)->toBe(StockMovementReason::Stocktaking)
        ->and($row->source_type)->toBe(StockDocumentType::Stocktake)
        ->and($row->source_id)->toBe($stocktake->id)
        ->and($row->source_number)->toBe($stocktake->number)
        ->and($row->user_id)->toBe($this->admin->id)
        ->and($row->stock_delta)->toBe(-1);

    $audit = AdminAuditEntry::query()->where('action', AuditAction::StocktakePosted->value)->sole();

    expect($audit->data)->toMatchArray(['number' => $stocktake->number, 'lines' => 2, 'surplus' => 2, 'shortage' => 1]);
});

it('never takes the stock below zero (IV-09)', function (): void {
    $product = sellable(['stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 0, $this->admin);
    takingOrder($product, 2, OrderStatus::Shipped);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($product->fresh()->stock_qty)->toBe(0)->and(stocktakeLine($stocktake, $product)->posted_delta)->toBe(-1);
});

it('leaves uncounted lines alone or counts them as zero (IV-02, IV-09)', function (string $mode, int $expected): void {
    $counted = sellable(['stock_qty' => 5]);
    $uncounted = sellable(['stock_qty' => 7]);
    $stocktake = startStocktake($this->admin, ['uncounted' => $mode]);
    count_($stocktake, $counted, 5, $this->admin);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($counted->fresh()->stock_qty)->toBe(5)
        ->and($uncounted->fresh()->stock_qty)->toBe($expected)
        // A line without a difference writes nothing.
        ->and(movements($counted))->toHaveCount(0);
})->with([['skip', 7], ['zero', 0]]);

it('recomputes the card of variants and reports more reservations than stock (IV-09)', function (): void {
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard([], $size);
    $s = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    $m = variantOf($card, [$size->values[1]], ['stock_qty' => 4]);
    takingOrder($card, 2, OrderStatus::Reserved, $s, OrderType::Reservation);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $s, 1, $this->admin);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($s->fresh()->stock_qty)->toBe(1)
        ->and($s->fresh()->reserved_qty)->toBe(2)
        ->and($card->fresh()->stock_qty)->toBe(5)
        ->and(app(StocktakeReport::class)->overReserved($stocktake))->toMatchArray([['sku' => $s->sku, 'name' => $card->name, 'variant_label' => stocktakeLine($stocktake, $s)->variant_label, 'stock' => 1, 'reserved' => 2]])
        ->and($m->fresh()->stock_qty)->toBe(4);
});

it('does not apply the difference of a removed variant to the card (IV-09)', function (): void {
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $s = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $s, 1, $this->admin);
    DB::table('product_variants')->where('id', $s->id)->delete();
    DB::table('products')->where('id', $card->id)->update(['has_variants' => false, 'stock_qty' => 5]);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($card->fresh()->stock_qty)->toBe(5)->and($stocktake->fresh()->status)->toBe(StocktakeStatus::Posted);
});

it('refuses any change after posting: no cancellation, deletion, count or second posting (IV-12)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 6, $this->admin);
    $service = app(StocktakeService::class);
    $service->post($stocktake, $this->admin);

    expect(fn () => $service->delete($stocktake, $this->admin))->toThrow(StocktakeException::class)
        ->and(fn () => $service->post($stocktake, $this->admin))->toThrow(StocktakeException::class)
        ->and(fn () => count_($stocktake, $product, 1, $this->admin))->toThrow(StocktakeException::class)
        ->and(fn () => $service->addByCode($stocktake, $product->sku, $this->admin))->toThrow(StocktakeException::class)
        ->and(fn () => $service->refreshBook($stocktake, $this->admin, stocktakeLine($stocktake, $product)->id))->toThrow(StocktakeException::class)
        ->and($product->fresh()->stock_qty)->toBe(6)
        ->and(method_exists($service, 'cancel'))->toBeFalse();
});

it('requires the switch and the right for every operation (IV-01)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $counter = staffWith(['stocktakes.view', 'stocktakes.create', 'stocktakes.update']);
    $stocktake = startStocktake($counter);
    count_($stocktake, $product, 4, $counter);
    $service = app(StocktakeService::class);

    expect(fn () => $service->post($stocktake, $counter))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->delete($stocktake, $counter))->toThrow(AuthorizationException::class)
        ->and(fn () => startStocktake(staffWith(['stocktakes.view'])))->toThrow(AuthorizationException::class);

    stocktaking(false);

    expect(fn () => $service->post($stocktake, $this->admin))->toThrow(AuthorizationException::class)
        ->and(fn () => count_($stocktake, $product, 1, $this->admin))->toThrow(AuthorizationException::class)
        ->and($product->fresh()->stock_qty)->toBe(5);
});

it('posts up to 300 lines in the request and more by a job (IV-10)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    Product::factory()->count(301)->inCategory($category)->create(['stock_qty' => 1]);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 3]);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    Queue::assertPushed(PostStocktakeChunk::class);
    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Posting)
        ->and(Product::query()->where('stock_qty', 3)->count())->toBe(0)
        ->and(fn () => count_($stocktake, Product::query()->first(), 1, $this->admin))->toThrow(StocktakeException::class)
        ->and(fn () => app(StocktakeService::class)->delete($stocktake, $this->admin))->toThrow(StocktakeException::class);
});

it('posts 20 000 lines by a chain of jobs, each under 40 s, and never twice (IV-10, NF-108)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    $now = now();
    $rows = [];

    for ($i = 1; $i <= 20000; $i++) {
        $rows[] = ['category_id' => $category->id, 'sku' => 'P-'.$i, 'name' => 'Товар '.$i, 'slug' => 'p-'.$i, 'base_price' => '10.00', 'final_price' => '10.00', 'stock_qty' => 1, 'search_text' => '', 'created_at' => $now, 'updated_at' => $now];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('products')->insert($chunk);
    }

    $stocktake = startStocktake($this->admin);
    app(StocktakeSnapshot::class)->step($stocktake->id);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    app(StocktakeService::class)->post($stocktake, $this->admin);

    $longest = 0.0;
    $jobs = 0;

    while ($stocktake->fresh()->status === StocktakeStatus::Posting) {
        $started = microtime(true);
        (new PostStocktakeChunk($stocktake->id))->handle(app(StocktakePoster::class));
        $longest = max($longest, microtime(true) - $started);
        $jobs++;
        // A repeated job (a retry, the browser fallback) finds only what is left.
        expect($jobs)->toBeLessThan(200);
    }

    (new PostStocktakeChunk($stocktake->id))->handle(app(StocktakePoster::class));

    expect($longest)->toBeLessThan(40)
        ->and(Product::query()->where('stock_qty', 2)->count())->toBe(20000)
        ->and(DB::table('stock_movements')->where('source_type', 'stocktake')->count())->toBe(20000)
        ->and($stocktake->fresh()->lines_posted)->toBe(20000);
});

it('finishes a posting that stopped half way without posting a line twice (IV-10)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    Product::factory()->count(350)->inCategory($category)->create(['stock_qty' => 1]);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    app(StocktakeService::class)->post($stocktake, $this->admin);

    // One batch and stop: the deadline has passed already.
    expect(app(StocktakePoster::class)->step($stocktake->id, microtime(true) - 1))->toBeFalse()
        ->and($stocktake->fresh()->progress_done)->toBe(200)
        ->and(app(StocktakePoster::class)->step($stocktake->id))->toBeTrue()
        ->and(app(StocktakePoster::class)->step($stocktake->id))->toBeTrue()
        ->and(Product::query()->where('stock_qty', 2)->count())->toBe(350)
        ->and(DB::table('stock_movements')->count())->toBe(350)
        ->and(Stocktake::query()->sole()->status)->toBe(StocktakeStatus::Posted);
});

it('runs the continuation from the browser when the queue is silent for a minute (IV-07, IV-10)', function (): void {
    Queue::fake();
    $category = Category::factory()->create();
    Product::factory()->count(310)->inCategory($category)->create(['stock_qty' => 1]);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    $service = app(StocktakeService::class);
    $service->post($stocktake, $this->admin);

    expect($service->needsFallback($stocktake->fresh()))->toBeFalse();
    $this->travel(61)->seconds();
    expect($service->needsFallback($stocktake->fresh()))->toBeTrue()
        ->and($service->browserStep($stocktake, $this->admin))->toBeFalse()
        ->and($stocktake->fresh()->status)->toBe(StocktakeStatus::Posted);
});

it('leaves purchase prices untouched (IV-11)', function (): void {
    $product = sellable(['stock_qty' => 5, 'cost_price' => '12.34']);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 2, $this->admin);
    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($product->fresh()->cost_price)->toBe('12.34');
});

it('adds one for an article or a variant barcode and refuses unknown values (IV-06)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]], ['barcode' => '4600000000017']);
    $stocktake = startStocktake($this->admin);
    $service = app(StocktakeService::class);

    $service->addByCode($stocktake, $product->sku, $this->admin);
    $service->addByCode($stocktake, ' '.$product->sku.' ', $this->admin);
    $service->addByCode($stocktake, '4600000000017', $this->admin);

    expect(stocktakeLine($stocktake, $product)->counted_qty)->toBe(2)
        ->and(stocktakeLine($stocktake, $variant)->counted_qty)->toBe(1)
        ->and($service->addByCode($stocktake, 'нет такого', $this->admin))->toBeNull()
        ->and($stocktake->fresh()->lines_counted)->toBe(2)
        ->and(fn () => $service->setCounted($stocktake, stocktakeLine($stocktake, $product)->id, 1000001, $this->admin))->toThrow(StocktakeException::class);

    count_($stocktake, $product, null, $this->admin);

    expect($stocktake->fresh()->lines_counted)->toBe(1);
});

it('flags a line whose order shipped after the snapshot, and posts the true stock after its refresh (IV-05, IV-13)', function (): void {
    // 10 pieces on the shelf, 2 of them already ordered: book 8, expected 10.
    $product = sellable(['stock_qty' => 10]);
    $order = takingOrder($product, 2);
    $other = sellable(['stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    $report = app(StocktakeReport::class);

    expect($report->ordersChangedToPost($stocktake))->toBe(0);

    // The order leaves the shop before the shelf is counted: no journal row is written.
    $journal = DB::table('stock_movements')->count();
    $order->update(['status' => OrderStatus::Shipped]);
    expect(DB::table('stock_movements')->count())->toBe($journal);

    count_($stocktake, $product, 8, $this->admin);
    count_($stocktake, $other, 3, $this->admin);
    $line = stocktakeLine($stocktake, $product);

    expect($report->ordersChangedToPost($stocktake))->toBe(1)
        ->and($report->ordersChangedOf($stocktake, $stocktake->items()->get()))->toBe([$line->id => true]);

    $this->actingAs($this->admin);
    $view = Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->assertSee('После снимка изменилось количество в неотгруженных заказах у позиций: 1')
        ->assertActionVisible('refresh_changed');
    expect($view->mountAction('post')->instance()->getMountedAction()->getModalDescription())->toContain('у 1 поз. после снимка изменилось');
    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])->assertSee('заказы изменились');
    Livewire::test(CountStocktake::class, ['record' => $stocktake->id])->assertSee('заказы изменились');

    $view->unmountAction()->callAction('refresh_changed');

    expect([$line->fresh()->book_qty, $line->fresh()->in_orders_qty, $line->fresh()->counted_qty])->toBe([8, 0, null])
        ->and(stocktakeLine($stocktake, $other)->counted_qty)->toBe(3)
        ->and($stocktake->fresh()->lines_counted)->toBe(1)
        ->and($report->ordersChangedToPost($stocktake->fresh()))->toBe(0);

    count_($stocktake, $product, 8, $this->admin);
    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($product->fresh()->stock_qty)->toBe(8);
});

it('does not flag orders that the expected quantity leaves out (IV-05)', function (): void {
    $product = sellable(['stock_qty' => 10]);
    $order = takingOrder($product, 2);
    $stocktake = startStocktake($this->admin, ['include_open_orders' => false]);
    $order->update(['status' => OrderStatus::Shipped]);

    expect(app(StocktakeReport::class)->ordersChanged($stocktake)->count())->toBe(0);
});
