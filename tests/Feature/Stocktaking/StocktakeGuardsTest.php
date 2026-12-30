<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Enums\OrderType;
use App\Enums\StocktakeStatus;
use App\Filament\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Resources\Stocktakes\Pages\StocktakeDiscrepancies;
use App\Filament\Resources\Stocktakes\Pages\ViewStocktake;
use App\Jobs\BuildStocktakeSnapshot;
use App\Jobs\PostStocktakeChunk;
use App\Jobs\ProcessStocktakeFile;
use App\Models\Category;
use App\Models\Export;
use App\Models\Product;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\Export\ExportManager;
use App\Services\Warehouse\StocktakeFileReader;
use App\Services\Warehouse\StocktakePoster;
use App\Services\Warehouse\StocktakeReport;
use App\Services\Warehouse\StocktakeService;
use App\Services\Warehouse\StocktakeSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
    $this->admin = User::factory()->admin()->create();
    stocktaking();
});

function manyProducts(int $count): void
{
    Product::factory()->count($count)->inCategory(Category::factory()->create())->create(['stock_qty' => 1]);
}

/** The public methods the three pages declare in app code: a new one is added here, with what it answers. */
const STOCKTAKE_PAGE_METHODS = [
    ViewStocktake::class => ['getTitle', 'mount', 'processStep'],
    CountStocktake::class => ['getTitle', 'mount', 'scan', 'table'],
    StocktakeDiscrepancies::class => ['booted', 'getTitle', 'mount', 'showTab', 'table'],
];

it('declares no public method on the stocktake pages beyond the allowed list (IV-06)', function (string $page): void {
    $declared = [];

    foreach ((new ReflectionClass($page))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (str_starts_with((string) $method->getFileName(), app_path())) {
            $declared[] = $method->getName();
        }
    }

    expect($declared)->toEqualCanonicalizing(STOCKTAKE_PAGE_METHODS[$page]);
})->with(array_keys(STOCKTAKE_PAGE_METHODS));

it('lets a blind counter call no method that returns a book figure (IV-06)', function (string $page, string $action): void {
    sellable(['sku' => 'BLIND-1', 'stock_qty' => 7357319]);
    $counter = staffWith(['stocktakes.view', 'stocktakes.create', 'stocktakes.update']);
    $stocktake = startStocktake($counter, ['hide_book_qty' => true]);
    $item = $stocktake->items()->sole();
    $this->actingAs($counter);

    foreach (['totals', 'postDescription', 'overReserved', 'stocktake', 'movementAfter', 'ordersChanged'] as $method) {
        // `ordersChanged` and the like are not public on any page.
        expect(fn () => Livewire::test($page, ['record' => $stocktake->id])->call($method))->toThrow(MethodNotFoundException::class);
    }

    // The only failures that may happen: a lifecycle method, refused arguments (so the body never ran) and Filament's own error on an unknown filter. Anything else fails the test: nothing is swallowed.
    $failures = [
        'mount' => DirectlyCallingLifecycleHooksNotAllowedException::class,
        'removeTableFilter' => Error::class,
    ];
    $answered = [];

    // Every public method the browser could call, with nothing and with the id of the line in each required argument.
    // Filament answers 403 to the methods it does not expose; whatever does answer must not carry the figure.
    foreach ((new ReflectionClass($page))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $name = $method->getName();

        if ($method->isStatic() || str_starts_with($name, '__')) {
            continue;
        }

        $required = array_fill(0, $method->getNumberOfRequiredParameters(), (string) $item->id);

        foreach (array_unique([$required, [(string) $item->id]], SORT_REGULAR) as $arguments) {
            $component = Livewire::test($page, ['record' => $stocktake->id]);

            try {
                $component->call($name, ...$arguments);
            } catch (MethodNotFoundException) {
                continue;
            } catch (Throwable $e) {
                // Arguments refused at the call: a wrong type or a missing one.
                $refused = ($e instanceof TypeError && str_contains($e->getMessage(), 'BoundMethod.php'))
                    || ($e instanceof BindingResolutionException && str_starts_with($e->getMessage(), 'Unable to resolve dependency'));

                if (! $refused) {
                    expect(isset($failures[$name]))->toBeTrue($name.' failed: '.$e->getMessage())
                        ->and($e)->toBeInstanceOf($failures[$name] ?? Throwable::class);
                }

                continue;
            }

            $state = (new ReflectionProperty($component, 'lastState'))->getValue($component);

            if ($state->getResponse()->getStatusCode() !== 200) {
                expect($state->getResponse()->getStatusCode())->toBe(403, $name);

                continue;
            }

            $answered[$name] = true;

            expect(json_encode($component->effects).json_encode($component->snapshot))->not->toContain('7357319', $name);
        }
    }

    expect(array_keys($answered))->toContain($action);
})->with(['view' => [ViewStocktake::class, 'processStep'], 'count' => [CountStocktake::class, 'scan']]);

it('keeps the report of a blind count closed to a counter (IV-06)', function (): void {
    sellable(['stock_qty' => 5]);
    $counter = staffWith(['stocktakes.view', 'stocktakes.create', 'stocktakes.update']);
    $stocktake = startStocktake($counter, ['hide_book_qty' => true]);
    $this->actingAs($counter);

    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])->assertForbidden();
});

it('limits fact uploads to 10 a minute per staff member (NF-111)', function (): void {
    sellable(['sku' => 'UP-1', 'stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    $this->actingAs($this->admin);
    $upload = fn (int $qty) => Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])
        ->callAction('upload', ['file' => UploadedFile::fake()->createWithContent('f.csv', "Артикул;Факт\nUP-1;{$qty}\n")]);

    for ($i = 1; $i <= 10; $i++) {
        $upload($i)->assertNotNotified(__('stocktaking.errors.rate_limit'));
    }

    $upload(11)->assertNotified(__('stocktaking.errors.rate_limit'));

    expect($stocktake->items()->value('counted_qty'))->toBe(10);
    $this->travel(61)->seconds();
    $upload(12);
    expect($stocktake->items()->value('counted_qty'))->toBe(12);
});

it('allows nothing on a stocktake or its report while the switch is off (IV-01)', function (): void {
    sellable();
    $stocktake = startStocktake($this->admin);
    $manager = app(ExportManager::class);
    $export = $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $this->admin);
    stocktaking(false);

    foreach (['view', 'update', 'delete', 'post'] as $ability) {
        expect(Gate::forUser($this->admin)->allows($ability, $stocktake))->toBeFalse($ability);
    }

    expect(Gate::forUser($this->admin)->allows('viewAny', Stocktake::class))->toBeFalse()
        ->and(Gate::forUser($this->admin)->allows('download', Export::query()->findOrFail($export->id)))->toBeFalse()
        ->and(fn () => $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], $this->admin))->toThrow(AuthorizationException::class)
        ->and(fn () => $manager->request(ExportType::Stocktake, ['stocktake_id' => $stocktake->id], null))->toThrow(AuthorizationException::class);
});

it('neither zeroes nor posts a line with an unreadable fact (IV-07, IV-09)', function (string $mode): void {
    $bad = sellable(['sku' => 'BAD', 'stock_qty' => 5]);
    $counted = sellable(['sku' => 'BAD-COUNTED', 'stock_qty' => 6]);
    $twice = sellable(['sku' => 'TWICE', 'stock_qty' => 7]);
    $untouched = sellable(['sku' => 'NONE', 'stock_qty' => 8]);
    $stocktake = startStocktake($this->admin, ['uncounted' => $mode]);
    count_($stocktake, $counted, 2, $this->admin);
    $path = (string) tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($path, "Артикул;Факт\nBAD;x\nBAD-COUNTED;-1\nTWICE;x\nTWICE;\nGHOST;1\n");
    app(StocktakeService::class)->attachFile($stocktake, $path, 'f.csv', $this->admin);
    unlink($path);
    $report = app(StocktakeReport::class);
    $totals = $report->totals($stocktake->refresh());

    expect($totals['problem'])->toBe(3)
        ->and($totals['uncounted'])->toBe(1)
        ->and($report->query($stocktake, StocktakeReport::TAB_DIFFERENCE)->pluck('sku')->all())->toBe($mode === 'zero' ? ['NONE'] : []);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect([$bad->fresh()->stock_qty, $counted->fresh()->stock_qty, $twice->fresh()->stock_qty])->toBe([5, 6, 7])
        ->and($untouched->fresh()->stock_qty)->toBe($mode === 'zero' ? 0 : 8);
})->with(['zero', 'skip']);

it('posts a line with a bad fact once its count is entered by hand (IV-06, IV-09)', function (): void {
    $product = sellable(['sku' => 'BAD', 'stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['issue' => StocktakeFileReader::ISSUE_BAD_QTY]);
    count_($stocktake, $product, 4, $this->admin);

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect($product->fresh()->stock_qty)->toBe(4);
});

it('does not change a unit deleted after the snapshot (IV-09)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 1, $this->admin);
    count_($stocktake, $variant, 1, $this->admin);
    $product->delete();
    $card->delete();
    $journal = DB::table('stock_movements')->count();

    app(StocktakeService::class)->post($stocktake, $this->admin);

    expect(Product::withTrashed()->find($product->id)->stock_qty)->toBe(5)
        ->and($variant->fresh()->stock_qty)->toBe(5)
        ->and(DB::table('stock_movements')->count())->toBe($journal)
        ->and($stocktake->items()->pluck('posted_delta')->all())->toBe([0, 0]);
});

it('stops reading while the switch is off but finishes a started posting (IV-01, IV-10)', function (): void {
    Queue::fake();
    manyProducts(301);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->delete();
    DB::table('stocktakes')->where('id', $stocktake->id)->update(['status' => StocktakeStatus::Loading->value, 'lines_total' => 0, 'progress_done' => 0]);
    stocktaking(false);

    (new BuildStocktakeSnapshot($stocktake->id))->handle(app(StocktakeSnapshot::class));
    DB::table('stocktakes')->where('id', $stocktake->id)->update(['file_path' => 'stocktakes/x/f.csv']);
    (new ProcessStocktakeFile($stocktake->id))->handle(app(StocktakeFileReader::class));

    Queue::assertNothingPushed();
    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Loading)->and($stocktake->items()->count())->toBe(0);

    stocktaking();
    DB::table('stocktakes')->where('id', $stocktake->id)->update(['file_path' => null]);
    (new BuildStocktakeSnapshot($stocktake->id))->handle(app(StocktakeSnapshot::class));
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    app(StocktakeService::class)->post($stocktake->fresh(), $this->admin);
    stocktaking(false);
    (new PostStocktakeChunk($stocktake->id))->handle(app(StocktakePoster::class));

    expect($stocktake->fresh()->status)->toBe(StocktakeStatus::Posted);
});

it('offers the browser fallback only to those who may do the work (IV-10)', function (): void {
    Queue::fake();
    manyProducts(301);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    app(StocktakeService::class)->post($stocktake, $this->admin);
    $this->travel(2)->minutes();

    $this->actingAs(staffWith(['stocktakes.view', 'stocktakes.update']));
    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->assertDontSee(__('stocktaking.progress.browser'));

    $this->actingAs($this->admin);
    Livewire::test(ViewStocktake::class, ['record' => $stocktake->id])->assertSee(__('stocktaking.progress.browser'));
});

it('shows the stored figure when a save is refused (IV-06)', function (): void {
    $product = sellable(['stock_qty' => 3]);
    $stocktake = startStocktake($this->admin);
    count_($stocktake, $product, 2, $this->admin);
    $line = stocktakeLine($stocktake, $product);
    $this->actingAs($this->admin);
    $page = Livewire::test(CountStocktake::class, ['record' => $stocktake->id])->instance();
    $column = $page->getTable()->getColumn('counted_qty')->record($line);
    DB::table('stocktakes')->where('id', $stocktake->id)->update(['status' => StocktakeStatus::Posting->value]);

    expect($column->updateState('9'))->toBe(2)->and($line->fresh()->counted_qty)->toBe(2);
});

it('loads a page of lines with at most 10 queries, however many there are (NF-109)', function (string $page): void {
    $size = optionWith('Размер', ['S']);
    variantOf(variantCard([], $size), [$size->values[0]], ['stock_qty' => 1, 'barcode' => '4600000000017']);
    manyProducts(60);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['counted_qty' => 2]);
    takingOrder(Product::query()->first(), 1, type: OrderType::Order);
    $this->actingAs($this->admin);
    $component = Livewire::test($page, ['record' => $stocktake->id]);
    $queries = function (int $perPage) use ($component): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->set('tableRecordsPerPage', $perPage);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $small = $queries(10);
    $large = $queries(50);

    expect($small)->toBeLessThanOrEqual(10)->and($large)->toBe($small);
})->with(['count' => [CountStocktake::class], 'report' => [StocktakeDiscrepancies::class]]);

it('leaves a unit deleted after the snapshot out of the totals and marks it in the report (IV-08, IV-09)', function (): void {
    $product = sellable(['stock_qty' => 5]);
    $size = optionWith('Размер', ['S']);
    $card = variantCard([], $size);
    $variant = variantOf($card, [$size->values[0]], ['stock_qty' => 5]);
    $kept = sellable(['stock_qty' => 5]);
    // Never counted: one deleted before posting, one after it, one with a file problem.
    $early = sellable(['stock_qty' => 5]);
    $late = sellable(['stock_qty' => 5]);
    $bad = sellable(['stock_qty' => 5]);
    $stocktake = startStocktake($this->admin, ['uncounted' => 'skip']);
    stocktakeLine($stocktake, $bad)->forceFill(['issue' => StocktakeFileReader::ISSUE_BAD_QTY])->save();
    count_($stocktake, $product, 1, $this->admin);
    count_($stocktake, $variant, 1, $this->admin);
    count_($stocktake, $kept, 4, $this->admin);
    $product->delete();
    $card->delete();
    $report = app(StocktakeReport::class);
    $counts = fn (array $totals): array => [$totals['uncounted'], $totals['uncounted_gone'], $totals['problem']];
    $tabRows = fn (): int => $report->query($stocktake, StocktakeReport::TAB_UNCOUNTED)->count();

    expect($counts($report->totals($stocktake->refresh())))->toBe([2, 0, 1]);
    $early->delete();
    expect($counts($report->totals($stocktake)))->toBe([1, 1, 1])->and($tabRows())->toBe(3);

    $totals = $report->totals($stocktake->refresh());
    expect([$totals['shortage_positions'], $totals['shortage_units']])->toBe([1, 1])
        ->and($report->withCost($report->query($stocktake, StocktakeReport::TAB_DIFFERENCE))->get()
            ->map(fn ($item): bool => $report->isGone($stocktake, $item))->sort()->values()->all())->toBe([false, true, true]);

    $this->actingAs($this->admin);
    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])
        ->assertSee(__('stocktaking.report.gone'))
        ->assertSee(__('stocktaking.report.uncounted_gone'));

    app(StocktakeService::class)->post($stocktake, $this->admin);
    $posted = $report->totals($stocktake->refresh());
    expect([$posted['shortage_positions'], $posted['shortage_units']])->toBe([1, 1]);

    // Units deleted after posting stay as they were: the written off difference and the uncounted line.
    $this->travel(1)->minutes();
    $kept->delete();
    $late->delete();
    $after = $report->totals($stocktake);
    $line = $report->withCost($report->query($stocktake, StocktakeReport::TAB_UNCOUNTED))->where('stocktake_items.product_id', $late->id)->sole();

    expect($after['shortage_units'])->toBe(1)
        ->and($counts($after))->toBe([1, 1, 1])
        ->and($report->isGone($stocktake, $line))->toBeFalse();
});

it('shows the rows with file problems in the totals, with the fact and the expected quantity (IV-07, IV-08)', function (): void {
    sellable(['sku' => 'BADQ', 'stock_qty' => 5]);
    $stocktake = startStocktake($this->admin);
    DB::table('stocktake_items')->where('stocktake_id', $stocktake->id)->update(['issue' => StocktakeFileReader::ISSUE_BAD_QTY, 'counted_qty' => 3]);
    $this->actingAs($this->admin);

    Livewire::test(StocktakeDiscrepancies::class, ['record' => $stocktake->id])
        ->assertSee(__('stocktaking.report.problem'))
        ->call('showTab', StocktakeReport::TAB_ISSUES)
        ->assertTableColumnVisible('counted_qty')
        ->assertTableColumnVisible('expected')
        ->assertTableColumnStateSet('counted_qty', 3, stocktakeLine($stocktake, Product::query()->sole()))
        ->assertTableColumnStateSet('expected', 5, stocktakeLine($stocktake, Product::query()->sole()));
});
