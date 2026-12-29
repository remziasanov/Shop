<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\PriceHistory\Pages\ListPriceHistory;
use App\Filament\Resources\PriceHistory\PriceHistoryResource;
use App\Filament\Resources\PriceLists\Pages\CreatePriceList;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\PriceLists\Pages\ListPriceLists;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\PriceLists\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Jobs\ImportPriceListItems;
use App\Models\AdminAuditEntry;
use App\Models\OrderItem;
use App\Models\PriceHistory;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\B2b\PriceLists\PriceListImporter;
use App\Services\B2b\PriceLists\PriceListRows;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Export\ExportManager;
use App\Settings\B2bSettings;
use App\Support\Money;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

beforeEach(function (): void {
    $this->withoutVite();
    contractsOn();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->service = app(PriceListService::class);
});

it('creates a list with a Latin unique code and ordered dates (CP-02)', function (): void {
    Livewire::test(CreatePriceList::class)->fillForm(['name' => 'Договор', 'code' => 'ACME-1'])->call('create')->assertHasNoFormErrors();

    foreach (['код', 'two words', 'acme-1'] as $code) {
        Livewire::test(CreatePriceList::class)->fillForm(['name' => 'Ещё', 'code' => $code])->call('create')->assertHasFormErrors(['code']);
    }

    Livewire::test(CreatePriceList::class)->fillForm(['name' => 'Даты', 'code' => 'd', 'valid_from' => '2027-02-02', 'valid_until' => '2027-02-01'])->call('create')->assertHasFormErrors(['valid_until']);
    expect(PriceList::query()->count())->toBe(1)->and(PriceList::query()->value('created_by_user_id'))->toBe($this->admin->id);
});

it('limits the lists to 200 and the rows to 5000 (CP-02)', function (): void {
    PriceList::factory()->count(PriceListService::MAX_LISTS)->create();
    expect(fn () => $this->service->create($this->admin, ['name' => 'x', 'code' => 'x']))->toThrow(ValidationException::class);

    $list = PriceList::query()->first();
    $product = gpProduct();
    PriceListItem::query()->insert(array_map(fn (int $qty): array => ['price_list_id' => $list->id, 'product_id' => $product->id, 'variant_key' => 0, 'min_qty' => $qty, 'price' => '1.00'], range(1, PriceListRows::MAX_ROWS)));

    expect(fn () => $this->service->setRow($this->admin, $list, $product->id, null, PriceListRows::MAX_ROWS + 1, '1'))->toThrow(ValidationException::class)
        ->and($this->service->setRow($this->admin, $list, $product->id, null, 1, '2'))->toBe('ok');
});

it('edits rows with history, a version bump and warnings (CP-06, CP-08)', function (): void {
    $product = gpProduct('100.00', ['cost_price' => '50.00']);
    $list = PriceList::factory()->create();

    Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $list, 'pageClass' => EditPriceList::class])
        ->callAction(TestAction::make('add')->table(), ['unit' => 'p:'.$product->id, 'min_qty' => 1, 'price' => '40,50'])
        ->assertHasNoFormErrors()
        ->assertNotified(__('b2b.price_lists.warnings.below_cost', ['price' => Money::format(4050), 'cost' => Money::format(5000)]))
        ->assertSee('40,50');

    $row = PriceListItem::query()->sole();
    expect($row->price)->toBe('40.50')->and($list->fresh()->version)->toBe(2);
    $history = PriceHistory::query()->where('price_list_id', $list->id)->sole();
    expect($history->field)->toBe('contract_price')->and($history->new_value)->toBe('40.50')->and($history->min_qty)->toBe(1);

    $this->service->removeRow($this->admin, $row);
    expect(PriceListItem::query()->count())->toBe(0)->and($list->fresh()->version)->toBe(3);
});

it('keeps the name of a deleted list in the order line and clears the assignments (CP-10)', function (): void {
    $customer = makeCustomer();
    $list = contractList([], $customer, ['name' => 'Договор А']);
    $item = OrderItem::factory()->create(['price_source' => 'contract']);
    $item->forceFill(['price_list_id' => $list->id, 'price_list_name' => 'Договор А'])->save();

    Livewire::test(ListPriceLists::class)->callTableAction('delete', $list);

    expect($customer->fresh()->price_list_id)->toBeNull()->and($item->fresh()->price_list_id)->toBeNull()
        ->and($item->fresh()->priceSourceName())->toBe('По договору: Договор А');
});

it('assigns a list on the card and to several customers, only with price_lists.assign (CP-08, RB-08)', function (): void {
    $list = PriceList::factory()->create(['name' => 'Договор Б']);
    $customers = [makeCustomer(), makeCustomer()];

    Livewire::test(ViewCustomer::class, ['record' => $customers[0]->uuid])->callAction('assign_price_list', ['price_list_id' => $list->id])->assertSee('Договор Б');
    Livewire::test(ListCustomers::class)->callTableBulkAction('assign_price_list', $customers, ['price_list_id' => $list->id]);
    expect($customers[1]->fresh()->price_list_id)->toBe($list->id)->and(AdminAuditEntry::query()->where('action', 'price_list.assigned')->count())->toBe(2);

    $viewer = staffWith(['customers.view', 'price_lists.view', 'price_lists.manage']);
    expect(fn () => $this->service->assign($viewer, [$customers[0]->id], null))->toThrow(AuthorizationException::class);
    $this->actingAs($viewer);
    Livewire::test(ViewCustomer::class, ['record' => $customers[0]->uuid])->assertActionHidden('assign_price_list');
});

it('asks each right for its own action (NF-174)', function (): void {
    $list = PriceList::factory()->create();
    $product = gpProduct();
    $viewer = staffWith(['price_lists.view']);

    expect(fn () => $this->service->create($viewer, ['name' => 'x', 'code' => 'y']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->setRow($viewer, $list, $product->id, null, 1, '1'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->delete($viewer, $list))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PriceListImporter::class)->start($viewer, $list, 'x', 'upsert'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ExportManager::class)->request(ExportType::ContractPriceList, ['price_list_id' => $list->id], staffWith(['customers.view'])))->toThrow(AuthorizationException::class);
});

it('has no menu, no pages and no files while contract prices are off (CP-01)', function (): void {
    $list = PriceList::factory()->create();
    $settings = app(B2bSettings::class);
    $settings->contract_prices_enabled = false;
    $settings->save();

    expect(PriceListResource::canViewAny())->toBeFalse();
    $this->get('/admin/contract-price-lists')->assertForbidden();
    expect(fn () => app(ExportManager::class)->request(ExportType::ContractPriceList, ['price_list_id' => $list->id], $this->admin))->toThrow(AuthorizationException::class);
});

it('imports a file of 5000 rows in queued steps and reports the unknown articles (CP-08, CP-12)', function (): void {
    Storage::fake('local');
    Queue::fake([ImportPriceListItems::class]);
    $products = Product::factory()->count(10)->create();
    $list = PriceList::factory()->create();
    $rows = [['Артикул', 'Цена', 'От количества']];

    for ($i = 0; $i < 4999; $i++) {
        $rows[] = [$products[$i % 10]->sku, '10,5', intdiv($i, 10) + 1];
    }

    $rows[] = ['NOPE', '1', 1];
    Storage::disk('local')->put('price-lists/a.xlsx', (string) file_get_contents(ImportFiles::xlsx(['Прайс' => $rows])));
    app(PriceListImporter::class)->start($this->admin, $list, 'price-lists/a.xlsx', 'upsert');

    $job = Queue::pushed(ImportPriceListItems::class)->first();
    $steps = 0;

    while ($job !== null) {
        Queue::fake([ImportPriceListItems::class]);
        app()->call([$job, 'handle']);
        $job = Queue::pushed(ImportPriceListItems::class)->first();
        $steps++;
    }

    expect(PriceListItem::query()->where('price_list_id', $list->id)->count())->toBe(4999)
        ->and($steps)->toBeGreaterThanOrEqual(1)
        ->and(Storage::disk('local')->exists('price-lists/a.xlsx'))->toBeFalse()
        ->and($this->admin->notifications()->first()->data['body'])->toContain('NOPE');
});

it('replaces everything in the «replace» mode and keeps the rows of unreadable lines (CP-08)', function (): void {
    Storage::fake('local');
    $variant = ProductVariant::factory()->create();
    $keep = gpProduct('10.00', ['sku' => 'KEEP']);
    $bad = gpProduct('10.00', ['sku' => 'BAD']);
    $gone = gpProduct('10.00', ['sku' => 'GONE']);
    $list = contractList([[$keep, 1, '1.00'], [$bad, 1, '2.00'], [$gone, 1, '3.00']]);
    PriceListItem::query()->update(['updated_at' => now()->subDay()]);
    Storage::disk('local')->put('price-lists/b.csv', "Артикул;Цена;От количества\nKEEP;1;1\nBAD;abc;1\n".$variant->sku.";7;3\n");

    app(PriceListImporter::class)->start($this->admin, $list, 'price-lists/b.csv', 'replace');

    expect(PriceListItem::query()->orderBy('product_id')->pluck('price')->all())->toBe(['7.00', '1.00', '2.00'])
        ->and(PriceListItem::query()->where('product_id', $gone->id)->exists())->toBeFalse();
});

it('refuses a file without the columns and writes the export with the import columns (CP-08, NF-177)', function (): void {
    Storage::fake('local');
    $list = contractList([[gpProduct('10.00', ['sku' => '=1+1', 'name' => '@cmd']), 5, '7.25']]);
    Storage::disk('local')->put('price-lists/c.csv', "Название;Сумма\nx;1\n");

    expect(fn () => app(PriceListImporter::class)->start($this->admin, $list, 'price-lists/c.csv', 'upsert'))->toThrow(ValidationException::class);

    $export = app(ExportManager::class)->request(ExportType::ContractPriceList, ['price_list_id' => $list->id], $this->admin);
    $rows = xlsxRows(Storage::disk('local')->path($export->file_path));

    expect($rows[1])->toBe(["'=1+1", '7.25', '5', "'@cmd"]);
});

it('shows contract price changes in the price history only with price_lists.view (CP-08, NF-174)', function (): void {
    $product = gpProduct('100.00');
    $list = PriceList::factory()->create(['name' => 'Секретный договор']);
    $this->service->setRow($this->admin, $list, $product->id, null, 1, '41');
    $row = PriceHistory::query()->where('price_list_id', $list->id)->sole();

    Livewire::test(ListPriceHistory::class)->assertCanSeeTableRecords([$row])->assertSee('Секретный договор');
    expect(PriceHistoryResource::fieldOptions())->toHaveKey(PriceListRows::HISTORY_FIELD);
    Livewire::test(EditProduct::class, ['record' => $product->id])->assertSee(PriceHistoryResource::fieldLabel(PriceListRows::HISTORY_FIELD));

    $this->actingAs(staffWith(['price_history.view', 'products.view', 'products.update']));
    Livewire::test(ListPriceHistory::class)->assertCanNotSeeTableRecords([$row])->assertDontSee('Секретный договор');
    expect(PriceHistoryResource::fieldOptions())->not->toHaveKey(PriceListRows::HISTORY_FIELD);
    Livewire::test(EditProduct::class, ['record' => $product->id])->assertDontSee(PriceHistoryResource::fieldLabel(PriceListRows::HISTORY_FIELD));
});

it('refuses a bad archive before reading it (CP-08, NF-177)', function (): void {
    Storage::fake('local');
    $list = PriceList::factory()->create();
    $path = ImportHarness::zip(['readme.txt' => 'not a workbook']);
    Storage::disk('local')->put('price-lists/bad.xlsx', (string) file_get_contents($path));
    Queue::fake();

    expect(fn () => app(PriceListImporter::class)->start($this->admin, $list, 'price-lists/bad.xlsx', 'upsert'))
        ->toThrow(ValidationException::class, __('b2b.price_lists.import.errors.rejected'));
    expect(Storage::disk('local')->exists('price-lists/bad.xlsx'))->toBeFalse();
    Queue::assertNothingPushed();
});
