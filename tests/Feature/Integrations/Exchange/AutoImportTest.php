<?php

declare(strict_types=1);

use App\Enums\ExchangeDirection;
use App\Enums\ExchangePauseReason;
use App\Enums\ExchangeRunState;
use App\Enums\ImportStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StatusChangeSource;
use App\Exceptions\ImportBusyException;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Filament\Resources\PriceHistory\Pages\ListPriceHistory;
use App\Jobs\AnalyzeImport;
use App\Jobs\CheckExchangeImport;
use App\Jobs\FetchExchangeFile;
use App\Mail\ExchangeAlertMail;
use App\Models\CustomerGroup;
use App\Models\ExchangeRun;
use App\Models\Import;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Import\ImportRunner;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Integrations\Exchange\ExchangeSafeguards;
use App\Services\Stock\StockService;
use App\Services\System\EnvironmentChecker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

afterEach(fn () => cleanExchangeFolders());

it('asks nothing and requests nothing while the exchange is off (IX-01)', function (array $values): void {
    exchangeOn($values);
    csvSource();
    Queue::fake();
    Http::fake();
    DB::enableQueryLog();

    $this->artisan('shop:integrations')->assertSuccessful();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'exchange'))->all())->toBe([]);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
})->with([
    'the exchange' => [['exchange_enabled' => false]],
    'the automatic import' => [['exchange_import_enabled' => false]],
    'never switched on' => [['exchange_enabled' => false, 'exchange_import_enabled' => false, 'exchange_seen' => false]],
]);

it('queues the sources that are due, by their schedule (IX-06, NF-175)', function (): void {
    exchangeOn();
    Queue::fake();
    $due = csvSource(['last_checked_at' => now()->subMinutes(56)]);
    csvSource(['last_checked_at' => now()->subMinutes(20)]);
    csvSource(['last_checked_at' => null, 'paused_at' => now(), 'pause_reason' => 'manual']);
    csvSource(['last_checked_at' => null, 'is_active' => false]);
    csvSource(['last_checked_at' => null, 'mapping' => null]);

    $this->artisan('shop:integrations')->assertSuccessful();

    Queue::assertPushed(FetchExchangeFile::class, 1);
    Queue::assertPushed(FetchExchangeFile::class, fn (FetchExchangeFile $job): bool => $job->sourceId === $due->id);
});

it('imports a changed file without an author and leaves an unchanged one alone (IX-06, IX-10)', function (): void {
    exchangeOn();
    $source = csvSource();
    $product = exchangeProduct('A-1', 10, '100.00');
    Http::fakeSequence()
        ->push(csvBody([['A-1', 7, '110.00'], ['NEW-9', 1, '1.00']]), 200, ['ETag' => '"v1"'])
        ->push('', 304)
        ->push(csvBody([['A-1', 7, '110.00'], ['NEW-9', 1, '1.00']]), 200, ['ETag' => '"v2"']);

    exchangeCheck($source);

    $import = Import::query()->sole();
    expect($import->status)->toBe(ImportStatus::Completed)
        ->and($import->user_id)->toBeNull()
        ->and($import->exchange_source_id)->toBe($source->id)
        ->and($product->refresh()->stock_qty)->toBe(7)
        ->and((string) $product->base_price)->toBe('110.00')
        // An unknown article is a note, not a new product.
        ->and(Product::query()->where('sku', 'NEW-9')->exists())->toBeFalse()
        ->and($import->issues()->where('message', __('integrations.exchange.notes.unknown_sku'))->count())->toBe(1);

    $movement = StockMovement::query()->where('source_id', $import->id)->where('source_type', 'import')->sole();
    expect($movement->actor)->toBe(StatusChangeSource::Exchange)
        ->and($movement->comment)->toBe('Обмен: 1С: остатки');

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ListPriceHistory::class)->assertSee('Обмен: 1С: остатки');

    $run = ExchangeRun::query()->sole();
    expect($run->state)->toBe(ExchangeRunState::Done)->and($run->rows)->toBe(2)->and($run->import_id)->toBe($import->id);

    // 304, then the same content under another ETag: no import either time.
    exchangeCheck($source);
    exchangeCheck($source);

    expect(Import::query()->count())->toBe(1)
        ->and(ExchangeRun::query()->where('state', ExchangeRunState::Unchanged->value)->count())->toBe(2)
        ->and($source->refresh()->last_etag)->toBe('"v2"');
    Http::assertSent(fn ($request): bool => $request->header('If-None-Match') === ['"v1"']);
});

it('reads an xlsx file and matches the columns by their names (IX-02)', function (): void {
    exchangeOn();
    $source = csvSource(['format' => 'xlsx']);
    $product = exchangeProduct('A-1', 10);
    Http::fake(fn () => Http::response(xlsxBody([['A-1', 3, 100]])));

    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(3);
});

it('updates a variant by its article alone (IX-06)', function (): void {
    exchangeOn(['exchange_max_price_change_percent' => 50]);
    $source = csvSource();
    $card = exchangeProduct('CARD', null, '200.00');
    $variant = ProductVariant::factory()->for($card)->create(['sku' => 'CARD-S', 'stock_qty' => 4, 'base_price' => null]);
    Http::fake(fn () => Http::response(csvBody([['CARD-S', 9, '210.00']])));

    exchangeCheck($source);

    expect($variant->refresh()->stock_qty)->toBe(9)->and((string) $variant->base_price)->toBe('210.00');
});

it('skips a row whose price jumps too far and applies the others (IX-06)', function (): void {
    exchangeOn();
    $source = csvSource();
    $jumped = exchangeProduct('A-1', 10, '100.00');
    $other = exchangeProduct('A-2', 10, '100.00');
    Http::fake(fn () => Http::response(csvBody([['A-1', 1, '300.00'], ['A-2', 2, '150.00']])));

    exchangeCheck($source);

    $import = Import::query()->sole();
    expect($jumped->refresh()->stock_qty)->toBe(10)
        ->and((string) $jumped->base_price)->toBe('100.00')
        ->and($other->refresh()->stock_qty)->toBe(2)
        ->and((string) $other->base_price)->toBe('150.00')
        ->and($import->skipped_count)->toBe(1)
        ->and($import->issues()->where('message', 'Цена изменилась слишком сильно')->count())->toBe(1);
});

it('stops before the first write on each safeguard, notifies once and waits (IX-06, IX-09)', function (string $body, string $code, array $sourceAttributes): void {
    exchangeOn();
    $source = csvSource($sourceAttributes);
    $products = collect(range(1, 10))->map(fn (int $n): Product => exchangeProduct('A-'.$n, 5));
    Http::fake(fn () => Http::response($body));
    $history = PriceHistory::query()->count();

    exchangeCheck($source);

    $import = Import::query()->sole();
    expect($import->status)->toBe(ImportStatus::AwaitingDecision)
        ->and($import->analysis['exchange']['halt'])->toBe($code)
        ->and($products->map(fn (Product $product): ?int => $product->refresh()->stock_qty)->unique()->all())->toBe([5])
        ->and($products->map(fn (Product $product): string => (string) $product->base_price)->unique()->all())->toBe(['100.00'])
        ->and(PriceHistory::query()->count())->toBe($history)
        ->and(StockMovement::query()->where('source_type', 'import')->count())->toBe(0)
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Halted);

    // The next round does not start anything.
    exchangeCheck($source);

    expect(Import::query()->count())->toBe(1);
    Http::assertSentCount(1);
    Mail::assertSent(ExchangeAlertMail::class, 1);
})->with([
    'no rows' => [fn () => csvBody([]), 'no_rows', []],
    'a column is gone' => [fn () => csvBody([['A-1', '120.00']], ['Артикул', 'Цена']), 'columns_changed', []],
    'the article column is gone' => [fn () => csvBody([['1', '120.00']], ['Остаток', 'Цена']), 'columns_changed', []],
    'too many errors' => [fn () => csvBody([...array_map(fn (int $n): array => ['A-'.$n, 1, '120'], range(1, 7)), ['A-8', 'x', '120'], ['A-9', 'x', '120'], ['A-10', 'x', '120']]), 'too_many_errors', []],
    'too many zeros' => [fn () => csvBody(array_map(fn (int $n): array => ['A-'.$n, $n <= 8 ? 0 : 5, '120'], range(1, 10))), 'too_many_zeros', []],
    'too few units with zeroing' => [fn () => csvBody(array_map(fn (int $n): array => ['A-'.$n, 5, '120'], range(1, 4))), 'too_many_zeros', ['missing_units' => 'zero']],
]);

it('stops when a zeroing source gets a file with fewer than half of the units (IX-06 д)', function (): void {
    exchangeOn(['exchange_max_zero_percent' => 100]);
    $source = csvSource(['missing_units' => 'zero']);
    $products = collect(range(1, 5))->map(fn (int $n): Product => exchangeProduct('A-'.$n, 5));
    Http::fake(fn () => Http::response(csvBody([['A-1', 1, '100'], ['A-2', 1, '100']])));

    exchangeCheck($source);

    expect(Import::query()->sole()->analysis['exchange']['halt'])->toBe('too_few_units')
        ->and($products->last()->refresh()->stock_qty)->toBe(5);
});

it('zeroes the units a file does not name when the source says so (IX-06)', function (): void {
    exchangeOn();
    $source = csvSource(['missing_units' => 'zero']);
    $named = exchangeProduct('A-1', 5);
    $named2 = exchangeProduct('A-2', 5);
    $missing = exchangeProduct('A-3', 5);
    Http::fake(fn () => Http::response(csvBody([['A-1', 4, '100'], ['A-2', 3, '100']])));

    exchangeCheck($source);

    expect($missing->refresh()->stock_qty)->toBe(0)
        ->and($named->refresh()->stock_qty)->toBe(4)
        ->and($named2->refresh()->stock_qty)->toBe(3)
        ->and(Import::query()->sole()->analysis['result']['zeroed'])->toBe(1);
});

it('applies the file on «Запустить всё равно» and drops it on «Отклонить» (IX-06)', function (): void {
    exchangeOn();
    $source = csvSource();
    $product = exchangeProduct('A-1', 5);
    $admin = User::factory()->admin()->create();
    Http::fake(fn () => Http::response(csvBody([['A-1', 0, '100']])));

    exchangeCheck($source);
    $import = Import::query()->sole();
    app(ExchangeImports::class)->runAnyway($admin, $import, app(ImportRunner::class));

    expect($product->refresh()->stock_qty)->toBe(0)
        ->and($import->refresh()->status)->toBe(ImportStatus::Completed)
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Done);

    DB::table('products')->where('id', $product->id)->update(['stock_qty' => 5]);
    $second = csvSource();
    exchangeCheck($second);
    $rejected = Import::query()->where('exchange_source_id', $second->id)->sole();
    app(ExchangeImports::class)->reject($admin, $rejected);

    expect($rejected->refresh()->status)->toBe(ImportStatus::Cancelled)
        ->and($product->refresh()->stock_qty)->toBe(5)
        ->and(ExchangeRun::query()->where('import_id', $rejected->id)->sole()->message_key)->toBe('integrations.exchange.halt.rejected');
});

it('lets one import run at a time, the manual or the automatic one (IX-06)', function (): void {
    exchangeOn();
    $source = csvSource();
    exchangeProduct('A-1', 5);
    Http::fake(fn () => Http::response(csvBody([['A-1', 4, '100']])));
    $admin = User::factory()->admin()->create();

    // A manual import is running: the automatic one waits and remembers nothing.
    $manual = Import::factory()->create(['status' => ImportStatus::Processing, 'last_activity_at' => now()]);
    exchangeCheck($source);
    Http::assertNothingSent();
    expect($source->refresh()->last_checked_at)->toBeNull();

    $manual->update(['status' => ImportStatus::Completed]);

    // An automatic import is running: a manual one is refused.
    Queue::fake();
    exchangeCheck($source);
    $auto = app(ExchangeImports::class)->running();
    expect($auto?->exchange_source_id)->toBe($source->id);

    // The wizard says so, and the automatic import itself cannot be opened there.
    $this->actingAs($admin);
    Livewire::test(CreateImport::class)->assertSee('Идёт автоимпорт «1С: остатки»');
    expect(fn () => app(ImportRunner::class)->start($auto, $admin))->toThrow(LogicException::class);

    $ready = ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Остаток'], ['A-1', '1']]));
    expect(fn () => app(ImportRunner::class)->start($ready, $admin))->toThrow(ImportBusyException::class, 'Идёт автоимпорт «1С: остатки»');
    expect($ready->refresh()->status)->toBe(ImportStatus::Analyzed);
});

it('does not run one source twice at once (IX-06, NF-180)', function (): void {
    exchangeOn();
    $source = csvSource();
    Http::fake();
    $lock = Cache::lock('exchange:source:'.$source->id, 60);
    $lock->get();

    exchangeCheck($source);
    $lock->release();

    Http::assertNothingSent();
});

it('subtracts the open orders of the shop from the stock of the file when the source says so (IX-11)', function (): void {
    exchangeOn(['exchange_orders_enabled' => false, 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 5);
    $order = Order::factory()->create(['created_at' => now()->addMinute()]);
    OrderItem::factory()->for($order)->create(['product_id' => $product->id, 'variant_id' => null, 'sku' => 'A-1', 'qty' => 2, 'stock_applied_qty' => 2]);
    Http::fake(fn () => Http::response(csvBody([['A-1', 10, '100']])));

    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(8);
});

it('applies nothing when the analysis fails or the file has too many rows (IX-06)', function (): void {
    exchangeOn(['exchange_max_rows' => 100]);
    $source = csvSource();
    $product = exchangeProduct('A-1', 5);
    Http::fake(fn () => Http::response(csvBody(array_map(fn (int $n): array => ['A-'.$n, 1, '100'], range(1, 101)))));

    exchangeCheck($source);

    expect(Import::query()->sole()->status)->toBe(ImportStatus::Failed)
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Failed)
        ->and($product->refresh()->stock_qty)->toBe(5);
});

it('notifies once after several failures and pauses the source after twenty (IX-09)', function (): void {
    exchangeOn(['exchange_notify_after' => 3]);
    $source = csvSource();
    Http::fake(fn () => Http::response('no', 500));

    foreach (range(1, 19) as $round) {
        exchangeCheck($source);
    }

    Mail::assertSent(ExchangeAlertMail::class, 1);
    expect($source->refresh()->paused_at)->toBeNull();

    exchangeCheck($source);
    exchangeCheck($source);

    expect($source->refresh()->failures_in_row)->toBe(20)
        ->and($source->pause_reason?->value)->toBe('failures')
        ->and(ExchangeRun::query()->where('message_key', 'integrations.exchange.errors.http_status')->count())->toBe(20);
    Mail::assertSent(ExchangeAlertMail::class, 2);
});

it('purges the journal by its terms (IX-10)', function (): void {
    exchangeOn(['exchange_journal_days' => 30]);
    $source = csvSource();
    $run = fn (string $state, int $days): ExchangeRun => ExchangeRun::factory()->create(['exchange_source_id' => $source->id, 'state' => $state, 'started_at' => now()->subDays($days)]);
    $oldUnchanged = $run('unchanged', 8);
    $newUnchanged = $run('unchanged', 6);
    $done = $run('done', 20);
    $old = $run('done', 31);

    $this->artisan('shop:cleanup')->assertSuccessful();

    expect(ExchangeRun::query()->pluck('id')->all())->toEqualCanonicalizing([$newUnchanged->id, $done->id]);
});

it('keeps the safeguards free of a float share (NF-180)', function (): void {
    expect(file_get_contents((new ReflectionClass(ExchangeSafeguards::class))->getFileName()))->not->toContain('float');
});

/** A request of the given type with one line of the product. */
function openRequest(Product $product, int $qty, OrderType $type = OrderType::Reservation, array $attributes = []): Order
{
    $order = Order::factory()->create(['type' => $type, 'status' => OrderStatus::New] + $attributes);
    OrderItem::factory()->for($order)->create(['product_id' => $product->id, 'variant_id' => $attributes['variant_id'] ?? null, 'sku' => $product->sku, 'qty' => $qty, 'stock_applied_qty' => 0]);

    return $order;
}

it('subtracts picked up reservations and leaves held ones to the reserve (IX-11)', function (): void {
    exchangeOn(['exchange_orders_enabled' => false, 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 20);
    $stock = app(StockService::class);

    $early = openRequest($product, 4);
    $stock->holdForReservation($early);
    $stock->completeReservation($early);

    $this->travel(5)->minutes();
    $held = openRequest($product, 2);
    $stock->holdForReservation($held);
    $picked = openRequest($product, 3);
    $stock->holdForReservation($picked);
    $stock->completeReservation($picked);
    $order = openRequest($product, 1, OrderType::Order);
    $stock->deductForOrder($order);
    $this->travelBack();

    Http::fake(fn () => Http::response(csvBody([['A-1', 16, '100']])));
    exchangeCheck($source);

    // 16 less the order (1) and the pick-up after the file (3); the earlier pick-up is in the file already.
    expect($product->refresh()->stock_qty)->toBe(12)->and($product->reserved_qty)->toBe(2);
});

it('subtracts by the export marks only once an export has succeeded (IX-11)', function (bool $exportedOnce, int $expected): void {
    exchangeOn(['exchange_orders_enabled' => true, 'exchange_orders_types' => ['order', 'reservation'], 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 20);
    $stock = app(StockService::class);

    // History from before the export was switched on.
    $this->travel(-2)->days();
    $old = openRequest($product, 5, OrderType::Order);
    $stock->deductForOrder($old);
    $pickedUp = openRequest($product, 2);
    $stock->holdForReservation($pickedUp);
    $stock->completeReservation($pickedUp);
    $known = openRequest($product, 3, OrderType::Order, ['exchange_exported_at' => now()]);
    $stock->deductForOrder($known);
    $this->travelBack();

    if ($exportedOnce) {
        ExchangeRun::factory()->create(['exchange_source_id' => null, 'direction' => ExchangeDirection::Out, 'state' => ExchangeRunState::Done]);
    }

    Http::fake(fn () => Http::response(csvBody([['A-1', 15, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe($expected);
})->with([
    'no export yet' => [false, 15],
    'after an export' => [true, 8],
]);

it('subtracts the kinds the export leaves out by the file time (IX-11)', function (): void {
    exchangeOn(['exchange_orders_enabled' => true, 'exchange_orders_types' => ['order'], 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 20);
    $stock = app(StockService::class);
    ExchangeRun::factory()->create(['exchange_source_id' => null, 'direction' => ExchangeDirection::Out, 'state' => ExchangeRunState::Done]);

    // Reservations are not exported: the one picked up before the file is in it, the later one is not.
    $before = openRequest($product, 4);
    $stock->holdForReservation($before);
    $stock->completeReservation($before);
    $this->travel(5)->minutes();
    $after = openRequest($product, 3);
    $stock->holdForReservation($after);
    $stock->completeReservation($after);
    $this->travelBack();

    Http::fake(fn () => Http::response(csvBody([['A-1', 16, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(13);
});

/** A picked up reservation of the product, made and completed now. */
function pickedUp(Product $product, int $qty): Order
{
    $stock = app(StockService::class);
    $request = openRequest($product, $qty);
    $stock->holdForReservation($request);
    $stock->completeReservation($request);
    // What the pick-up of the shop leaves behind: the final status.
    $request->refresh()->forceFill(['status' => OrderStatus::Completed])->save();

    return $request;
}

/** An order of the product in the given status, taken from stock now. */
function takenOrder(Product $product, int $qty, OrderStatus $status): Order
{
    $order = openRequest($product, $qty, OrderType::Order);
    app(StockService::class)->deductForOrder($order);
    $order->forceFill(['status' => $status])->save();

    return $order;
}

/** A source that subtracts, with the export on and its position one day back. */
function exportedSource(array $settings): array
{
    exchangeOn($settings + [
        'exchange_orders_enabled' => true,
        'exchange_orders_cursor' => [now()->subDay()->format('Y-m-d H:i:s'), 0],
        'exchange_max_zero_percent' => 100,
    ]);

    return [csvSource(['options' => ['stock_minus_open' => true]]), exchangeProduct('A-1', 100)];
}

it('does not subtract the past pick-ups once reservations are added to the export (IX-11)', function (): void {
    [$source, $product] = exportedSource(['exchange_orders_types' => ['order', 'reservation']]);
    $this->travel(-2)->days();

    foreach (range(1, 10) as $unused) {
        pickedUp($product, 3);
    }

    $this->travelBack();
    // After the position, before the file: the export has still to carry it.
    $this->travel(-1)->hours();
    pickedUp($product, 4);
    $this->travelBack();
    $this->travel(5)->minutes();
    pickedUp($product, 2);
    $this->travelBack();

    Http::fake(fn () => Http::response(csvBody([['A-1', 50, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(44);
});

it('splits the requests at the export position by updated_at and then id (IX-11)', function (int $idOffset, int $expected): void {
    exchangeOn(['exchange_orders_enabled' => true, 'exchange_orders_types' => ['reservation'], 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 20);
    $this->travel(-2)->days();
    $request = pickedUp($product, 3);
    $this->travelBack();
    exchangeOn([
        'exchange_orders_enabled' => true,
        'exchange_orders_types' => ['reservation'],
        'exchange_orders_cursor' => [$request->updated_at->format('Y-m-d H:i:s'), $request->id + $idOffset],
        'exchange_max_zero_percent' => 100,
    ]);

    Http::fake(fn () => Http::response(csvBody([['A-1', 10, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe($expected);
})->with([
    'at the position: passed by' => [0, 10],
    'just after it: still to be carried' => [-1, 7],
]);

it('takes the lesser of the positions of the shop and of a live API receiver (IX-09, IX-11)', function (?int $shop, ?int $api, int $expected, int $idleDays = 0): void {
    exchangeOn(['exchange_orders_enabled' => true, 'exchange_orders_types' => ['reservation'], 'exchange_max_zero_percent' => 100]);
    $source = csvSource(['options' => ['stock_minus_open' => true]]);
    $product = exchangeProduct('A-1', 20);
    $this->travel(-2)->days();
    $request = pickedUp($product, 3);
    $this->travelBack();
    $position = fn (?int $offset): ?array => $offset === null ? null : [$request->updated_at->format('Y-m-d H:i:s'), $request->id + $offset];
    exchangeOn([
        'exchange_orders_enabled' => true,
        'exchange_orders_types' => ['reservation'],
        'exchange_orders_cursor' => $position($shop),
        'exchange_orders_api_cursor' => $position($api),
        'exchange_orders_api_read_at' => $api === null ? null : now()->subDays($idleDays)->toIso8601String(),
        'exchange_max_zero_percent' => 100,
    ]);
    ExchangeRun::factory()->create(['direction' => ExchangeDirection::Out, 'state' => ExchangeRunState::Done, 'exchange_source_id' => null]);

    Http::fake(fn () => Http::response(csvBody([['A-1', 10, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe($expected);
})->with([
    'only the API, which has passed it' => [null, 0, 10],
    'only the API, which has not' => [null, -1, 7],
    'the shop behind the API' => [-1, 0, 7],
    'the API behind the shop' => [0, -1, 7],
    'both past it' => [0, 0, 10],
    'the API behind, idle for less than 7 days' => [0, -1, 7, 6],
    'the API behind, idle for more: the shop position alone' => [0, -1, 10, 8],
    'only an API idle for more: as with no position' => [null, 0, 7, 8],
]);

it('subtracts the open orders of a status added to the export until the export carries them (IX-11)', function (): void {
    [$source, $product] = exportedSource([
        'exchange_orders_types' => ['order'],
        'exchange_orders_statuses' => ['completed', 'confirmed'],
    ]);
    $this->travel(-2)->days();
    // Behind the position, but open: its next change moves it past the position, and the export carries it then.
    takenOrder($product, 5, OrderStatus::Confirmed);
    // A status that is not exported and can still change: the export will carry it then.
    takenOrder($product, 7, OrderStatus::New);
    $this->travelBack();
    $this->travel(5)->minutes();
    takenOrder($product, 2, OrderStatus::Confirmed);
    $this->travelBack();

    Http::fake(fn () => Http::response(csvBody([['A-1', 50, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(36);
});

it('takes the file time for a final status the export leaves out, and nothing for a marked request (IX-11)', function (): void {
    [$source, $product] = exportedSource([
        'exchange_orders_types' => ['order'],
        'exchange_orders_statuses' => ['confirmed'],
    ]);
    $this->travel(-1)->hours();
    // Completed is not exported and never changes again.
    takenOrder($product, 5, OrderStatus::Completed);
    // Exported while its kind was in the list: the accounting program has it.
    pickedUp($product, 6)->forceFill(['exchange_exported_at' => now()])->save();
    $this->travelBack();
    $this->travel(5)->minutes();
    takenOrder($product, 2, OrderStatus::Completed);
    pickedUp($product, 1)->forceFill(['exchange_exported_at' => now()])->save();
    $this->travelBack();

    Http::fake(fn () => Http::response(csvBody([['A-1', 50, '100']])));
    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(48);
});

it('applies nothing when the analysis of an automatic import runs over its budget (IX-06, IX-13)', function (): void {
    exchangeOn();
    $source = csvSource();
    $product = exchangeProduct('A-1', 5);
    Http::fake(fn () => Http::response(csvBody([['A-1', 4, '120']])));
    Queue::fake();

    exchangeCheck($source);
    $import = Import::query()->sole();
    (new AnalyzeImport($import->id))->failed(null);

    expect($import->refresh()->status)->toBe(ImportStatus::Failed)
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Failed)
        ->and($product->refresh()->stock_qty)->toBe(5)
        ->and((string) $product->base_price)->toBe('100.00');
    Queue::assertNotPushed(CheckExchangeImport::class);
});

it('pauses a source with an unreadable address at once and says so once (IX-09, NF-177)', function (): void {
    exchangeOn();
    $source = csvSource();
    DB::table('exchange_sources')->where('id', $source->id)->update(['url' => 'broken']);
    Http::fake();

    exchangeCheck($source);
    exchangeCheck($source);

    expect($source->refresh()->pause_reason)->toBe(ExchangePauseReason::Unreadable)
        ->and($source->failures_in_row)->toBe(1);
    Http::assertNothingSent();
    Mail::assertSent(ExchangeAlertMail::class, 1);
    Mail::assertSent(ExchangeAlertMail::class, fn (ExchangeAlertMail $mail): bool => str_contains($mail->render(), 'Источник приостановлен'));

    $row = collect(app(EnvironmentChecker::class)->run())->firstWhere('key', 'exchange_sources');
    expect($row->value)->toContain('нечитаемых: 1');
});

/** An import that waits at the mapping step, with the given number of columns. */
function uploadedImport(int $columns): Import
{
    $headers = array_map(fn (int $n): string => 'Колонка '.$n, range(1, $columns));
    $import = Import::factory()->create(['status' => ImportStatus::Uploaded, 'file_path' => 'pending']);
    $path = 'imports/'.$import->id.'/source.csv';
    Storage::disk('local')->put($path, (string) file_get_contents(ImportFiles::csv([$headers, array_fill(0, $columns, '1')])));
    $import->update(['file_path' => $path]);

    return $import;
}

it('adds no query to the mapping step while the exchange was never on (NF-173, NF-176)', function (): void {
    exchangeOn(['exchange_enabled' => false, 'exchange_import_enabled' => false, 'exchange_seen' => false]);
    $this->actingAs(User::factory()->admin()->create());

    $render = function (int $columns): array {
        $import = uploadedImport($columns);
        $page = Livewire::withQueryParams(['import' => $import->id])->test(CreateImport::class)->assertSee('Колонка '.$columns);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('$refresh');
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $few = $render(3);
    $many = $render(30);
    $imports = fn (array $queries): int => count(array_filter($queries, fn (string $query): bool => preg_match('/from .imports./', $query) === 1));

    // As before the exchange: the step and the view read the import once each.
    expect($imports($many))->toBe(2)
        ->and(count($many))->toBe(count($few))
        ->and(array_filter($many, fn (string $query): bool => str_contains($query, 'exchange') || str_contains($query, 'customer_groups')))->toBe([]);
});

it('reads the customer groups once for the mapping of a CommerceML sample (IX-07)', function (): void {
    exchangeOn();
    $this->actingAs(User::factory()->admin()->create());
    CustomerGroup::factory()->create();
    $source = csvSource(['format' => 'commerceml']);
    $import = uploadedImport(10);
    $import->forceFill(['exchange_source_id' => $source->id])->save();
    $page = Livewire::withQueryParams(['import' => $import->id])->test(CreateImport::class);
    DB::enableQueryLog();
    $page->call('$refresh');

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'customer_groups')))->toHaveCount(1);
});
