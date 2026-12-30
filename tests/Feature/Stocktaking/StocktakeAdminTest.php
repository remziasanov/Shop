<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\StocktakeStatus;
use App\Filament\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Resources\Stocktakes\Pages\ListStocktakes;
use App\Filament\Resources\Stocktakes\Pages\StocktakeDiscrepancies;
use App\Filament\Resources\Stocktakes\Pages\ViewStocktake;
use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Warehouse\StocktakeReport;
use App\Settings\WarehouseSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

const BOOK_FIGURE = '/(?<![\w-])7357(?![\w-])/';

beforeEach(function (): void {
    Storage::fake('local');
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->admin = User::factory()->admin()->create();
});

it('is off after an update: no menu entry and every page is 404 (IV-01)', function (): void {
    $this->actingAs($this->admin);
    $stocktake = Stocktake::factory()->create();

    expect(app(WarehouseSettings::class)->stocktaking_enabled)->toBeFalse()
        ->and(StocktakeResource::canAccess())->toBeFalse();

    foreach (['index', 'view', 'count', 'report'] as $page) {
        $this->get(StocktakeResource::getUrl($page, $page === 'index' ? [] : ['record' => $stocktake]))->assertNotFound();
    }
});

it('opens the pages by right only (IV-01)', function (): void {
    stocktaking();
    sellable();
    $stocktake = startStocktake($this->admin);
    $urls = fn (string $page): string => StocktakeResource::getUrl($page, $page === 'index' ? [] : ['record' => $stocktake]);

    $this->actingAs(staffWith(['orders.view']))->get($urls('index'))->assertForbidden();

    $this->actingAs(staffWith(['stocktakes.view']))->get($urls('view'))->assertOk();
    $this->get($urls('index'))->assertOk()->assertSee($stocktake->number);
    $this->get($urls('report'))->assertOk();
    $this->get($urls('count'))->assertForbidden();

    $this->actingAs($this->admin)->get($urls('count'))->assertOk();
});

it('starts from the list and hides the button while one is open (IV-01, IV-02)', function (): void {
    stocktaking();
    sellable(['stock_qty' => 3]);
    $this->actingAs($this->admin);

    Livewire::test(ListStocktakes::class)->callAction('start', ['scope' => 'all', 'uncounted' => 'zero', 'include_open_orders' => true, 'hide_book_qty' => false])
        ->assertHasNoActionErrors();

    $stocktake = Stocktake::query()->sole();

    expect($stocktake->uncounted->value)->toBe('zero')->and($stocktake->created_by_user_id)->toBe($this->admin->id);
    Livewire::test(ListStocktakes::class)->assertActionDisabled('start');
});

it('saves a count per row, adds one by the scanner field and posts from the page (IV-06, IV-09)', function (): void {
    stocktaking();
    $product = sellable(['sku' => 'SCAN-1', 'stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    $line = stocktakeLine($stocktake, $product);
    $this->actingAs($this->admin);

    Livewire::test(CountStocktake::class, ['record' => $stocktake->id])
        ->assertCanSeeTableRecords([$line])
        ->call('updateTableColumnState', 'counted_qty', (string) $line->id, '2')
        ->set('code', 'SCAN-1')->call('scan')->assertSee('факт 3')
        ->set('code', 'nothing')->call('scan')->assertSee('В инвентаризации нет позиции');

    expect($line->fresh()->counted_qty)->toBe(3);

    Livewire::test(CountStocktake::class, ['record' => $stocktake->id])
        ->call('updateTableColumnState', 'counted_qty', (string) $line->id, '-1');

    expect($line->fresh()->counted_qty)->toBe(3);

    Livewire::test(CountStocktake::class, ['record' => $stocktake->id])
        ->call('updateTableColumnState', 'counted_qty', (string) $line->id, '5');

    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->assertActionVisible('post')
        ->callAction('post');

    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Posted)->and($product->fresh()->stock_qty)->toBe(5);
    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->assertActionHidden('post')->assertActionHidden('delete')->assertActionHidden('upload');
});

it('shows no book figure to a blind counter, in no response (IV-06)', function (): void {
    // As a number of its own: random tokens and checksums of the page may hold the same four digits.
    stocktaking();
    sellable(['sku' => 'BLIND-1', 'name' => 'Слепой товар', 'stock_qty' => 7357]);
    $counter = staffWith(['stocktakes.view', 'stocktakes.create', 'stocktakes.update']);
    $stocktake = startStocktake($counter, ['hide_book_qty' => true]);
    $this->actingAs($counter);

    $component = Livewire::test(CountStocktake::class, ['record' => $stocktake->id]);
    expect($component->html())->not->toMatch(BOOK_FIGURE)->and(json_encode($component->snapshot))->not->toMatch(BOOK_FIGURE);

    $component->set('code', 'BLIND-1')->call('scan');
    expect($component->html())->not->toMatch(BOOK_FIGURE)->and(json_encode($component->effects))->not->toMatch(BOOK_FIGURE);

    $view = Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->assertActionHidden('report')->assertActionHidden('export_report');
    expect($view->html())->not->toMatch(BOOK_FIGURE)->not->toContain(__('stocktaking.report.totals'));

    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])->assertForbidden();

    // The same page for the one who posts.
    $this->actingAs($this->admin);
    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])->assertOk()->assertSee('7357');
});

it('shows the discrepancies, their sums and the movement after the snapshot (IV-08)', function (): void {
    stocktaking();
    $short = sellable(['sku' => 'SHORT', 'stock_qty' => 10, 'cost_price' => '100.10']);
    $over = sellable(['sku' => 'OVER', 'stock_qty' => 1]);
    $same = sellable(['sku' => 'SAME', 'stock_qty' => 2, 'cost_price' => '5.00']);
    $none = sellable(['sku' => 'NONE', 'stock_qty' => 4]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $short, 7, $this->admin);
    count_($stocktake, $over, 3, $this->admin);
    count_($stocktake, $same, 2, $this->admin);
    takingOrder($short, 2, OrderStatus::Shipped);
    $report = app(StocktakeReport::class);

    expect($report->totals($stocktake))->toBe([
        'surplus_positions' => 1, 'surplus_units' => 2, 'surplus_sum' => 0,
        'shortage_positions' => 1, 'shortage_units' => 3, 'shortage_sum' => 30030,
        'without_cost' => 1, 'without_cost_percent' => 50, 'uncounted' => 1, 'problem' => 0, 'uncounted_gone' => 0,
    ]);

    $lines = fn (string $tab): array => $report->query($stocktake, $tab)->orderBy('id')->pluck('sku')->all();

    expect($lines('difference'))->toBe(['SHORT', 'OVER'])->and($lines('match'))->toBe(['SAME'])->and($lines('uncounted'))->toBe(['NONE'])
        ->and($report->movementsAfter($stocktake, [stocktakeLine($stocktake, $short)->id, stocktakeLine($stocktake, $over)->id]))
        ->toBe([stocktakeLine($stocktake, $short)->id => -2]);

    $this->actingAs($this->admin);
    $page = Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])
        ->assertCanSeeTableRecords([stocktakeLine($stocktake, $short), stocktakeLine($stocktake, $over)])
        ->assertCanNotSeeTableRecords([stocktakeLine($stocktake, $same)])
        ->assertSee('300,30');
    $page->call('showTab', 'uncounted')->assertCanSeeTableRecords([stocktakeLine($stocktake, $none)]);

    $view = Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->mountAction('post');

    expect($view->instance()->getMountedAction()->getModalDescription())->toContain('Излишек: 2 шт.')->toContain('Недостача: 3 шт.')->toContain('Непосчитанных позиций: 1');
});

it('uploads a file from the page and offers the browser fallback when the queue is silent (IV-07)', function (): void {
    stocktaking();
    sellable(['sku' => 'UP-1', 'stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    $this->actingAs($this->admin);

    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->callAction('upload', ['file' => UploadedFile::fake()->createWithContent('f.csv', "Артикул;Факт\nUP-1;8\n")])
        ->assertHasNoActionErrors();

    expect($stocktake->items()->value('counted_qty'))->toBe(8);

    Queue::fake();
    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->callAction('upload', ['file' => UploadedFile::fake()->createWithContent('f.csv', "Артикул;Факт\nUP-1;9\n")]);

    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->assertDontSee(__('stocktaking.progress.browser'));
    $this->travel(2)->minutes();
    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->assertSee(__('stocktaking.progress.browser'))
        ->call('processStep')->assertReturned(false);

    expect($stocktake->items()->value('counted_qty'))->toBe(9)->and($stocktake->fresh()->status)->toBe(StocktakeStatus::Draft);
});

it('refreshes a line from the report (IV-08)', function (): void {
    stocktaking();
    $product = sellable(['stock_qty' => 10]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 9, $this->admin);
    takingOrder($product, 4, OrderStatus::Shipped);
    $line = stocktakeLine($stocktake, $product);
    $this->actingAs($this->admin);

    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])->callTableAction('refresh', $line);

    expect($line->fresh()->book_qty)->toBe(6)->and($line->fresh()->counted_qty)->toBeNull();
});
