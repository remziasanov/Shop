<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\PriceChangeSource;
use App\Exceptions\ImportRefusedException;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Jobs\SendPriceListNotice;
use App\Mail\PriceListExpiringMail;
use App\Models\Customer;
use App\Models\PriceHistory;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\B2b\PriceLists\ContractPriceExplanation;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Demo\DemoContractSeeder;
use App\Services\Import\ColumnMapper;
use App\Services\Import\ImportRunner;
use App\Services\Import\ImportWizard;
use App\Settings\B2bSettings;
use App\Settings\NotificationSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

beforeEach(function (): void {
    contractsOn();
});

function contractApiPut(array $items, string $token): array
{
    return array_column(apiCall(test(), 'PUT', 'prices', $token, ['items' => $items])->assertOk()->json('items'), 'result');
}

it('adds, updates and removes price list rows through PUT /prices, with history of the token (CP-11)', function (): void {
    apiOn();
    [$apiToken, $token] = apiToken([ApiAbility::PricesRead, ApiAbility::PricesWrite]);
    $apiToken->forceFill(['created_by_user_id' => User::factory()->admin()->create()->id])->save();
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);
    $list = PriceList::factory()->create(['code' => 'Acme']);
    $row = fn (array $extra = []): array => ['sku' => 'A-1', 'price' => '80', 'price_list' => 'acme', ...$extra];

    expect(contractApiPut([$row(), $row(['price' => '70', 'min_qty' => 10])], $token))->toBe(['ok', 'ok'])
        ->and(contractApiPut([$row()], $token))->toBe(['unchanged'])
        ->and(contractApiPut([$row(['price' => '81']), $row(['price' => null, 'min_qty' => 10])], $token))->toBe(['ok', 'ok'])
        ->and(contractApiPut([$row(['group' => 'opt']), $row(['compare_at_price' => '90']), ['sku' => 'A-1', 'price' => null], $row(['price' => 80])], $token))->toBe(['invalid', 'invalid', 'invalid', 'invalid'])
        ->and(contractApiPut([$row(['price_list' => 'nope'])], $token))->toBe(['unknown_price_list']);

    expect(PriceListItem::query()->pluck('price', 'min_qty')->all())->toBe([1 => '81.00'])
        ->and($product->fresh()->base_price)->toBe('100.00')
        ->and($list->fresh()->version)->toBeGreaterThan(1)
        ->and(PriceHistory::query()->where('price_list_id', $list->id)->pluck('api_token_id')->unique()->all())->toBe([$apiToken->id])
        ->and(PriceHistory::query()->where('price_list_id', $list->id)->value('source'))->toBe(PriceChangeSource::Api);
});

it('writes price list rows only for a token of a staff member with price_lists.manage and only while on (CP-11)', function (): void {
    apiOn();
    [$apiToken, $token] = apiToken([ApiAbility::PricesWrite]);
    $apiToken->forceFill(['created_by_user_id' => staffWith(['api_tokens.manage', 'price_lists.view'])->id])->save();
    Product::factory()->create(['sku' => 'A-1']);
    PriceList::factory()->create(['code' => 'acme']);
    $row = ['sku' => 'A-1', 'price' => '80', 'price_list' => 'acme'];

    // An existing and a missing code answer the same: codes cannot be probed.
    expect(contractApiPut([$row, ['price_list' => 'nope'] + $row], $token))->toBe(['forbidden_price_list', 'forbidden_price_list']);

    $apiToken->forceFill(['created_by_user_id' => User::factory()->admin()->create()->id])->save();
    $settings = app(B2bSettings::class);
    $settings->contract_prices_enabled = false;
    $settings->save();

    expect(contractApiPut([$row], $token))->toBe(['unknown_price_list'])->and(PriceListItem::query()->count())->toBe(0);
});

it('loads «Цена: прайс код» columns of a catalog import, unknown codes ignored (CP-11)', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);
    $variant = ProductVariant::factory()->create(['sku' => 'V-1']);
    $card = $variant->product->sku;
    $list = PriceList::factory()->create(['code' => 'Acme_1']);
    PriceListItem::factory()->create(['price_list_id' => $list->id, 'product_id' => $product->id, 'min_qty' => 5, 'price' => '1.00']);

    expect(app(ColumnMapper::class)->autoMap(['Артикул', 'Цена: прайс Acme_1', 'Цена: прайс Acme_1 от 5']))->toBe([0 => 'sku', 1 => 'pl:acme_1', 2 => 'pl:acme_1:5']);

    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Артикул карточки', 'Цена: прайс Acme_1', 'Цена: прайс Acme_1 от 5', 'Цена: прайс нет'],
        ['A-1', '', '70', '-', '1'],
        ['V-1', $card, '60,50', '', ''],
    ]), ['mode' => ImportMode::PricesStock, 'user_id' => User::factory()->admin()->create()->id]));

    expect(PriceListItem::query()->orderBy('product_id')->pluck('price')->all())->toBe(['70.00', '60.50'])
        ->and(PriceHistory::query()->where('price_list_id', $list->id)->where('import_id', $import->id)->count())->toBe(3)
        ->and($list->fresh()->version)->toBeGreaterThan(1);
});

it('loads no price list column for an author without price_lists.manage, whatever the code (CP-11, NF-174)', function (): void {
    Storage::fake('local');
    $product = Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);
    $list = PriceList::factory()->create(['code' => 'acme']);
    PriceListItem::factory()->create(['price_list_id' => $list->id, 'product_id' => $product->id, 'price' => '50.00']);
    $manager = staffWith(['imports.view', 'imports.run', 'price_lists.view']);

    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $import = ImportHarness::run(ImportHarness::analyzed(ImportFiles::csv([
        ['Артикул', 'Цена', 'Цена: прайс acme', 'Цена: прайс nope'],
        ['A-1', '120', '0,01', '-'],
    ]), ['mode' => ImportMode::PricesStock, 'user_id' => $manager->id]));

    $warnings = $import->analysis['mapping_warnings'];
    expect(PriceListItem::query()->pluck('price')->all())->toBe(['50.00'])
        ->and($product->fresh()->base_price)->toBe('120.00')
        ->and($import->mapping)->toBe([0 => 'sku', 1 => 'price', 2 => null, 3 => null])
        ->and($warnings)->toBe([
            __('b2b.price_lists.import.forbidden', ['header' => 'Цена: прайс acme']),
            __('b2b.price_lists.import.forbidden', ['header' => 'Цена: прайс nope']),
        ]);

    // The mapping step neither applies nor offers the targets, and a hand-made mapping is not kept.
    $wizard = app(ImportWizard::class);
    $columns = $wizard->columns($import->fresh(), null, useSavedMapping: false);
    expect($columns['mapping'])->not->toContain('pl:acme')
        ->and(array_keys($wizard->targetOptions($columns['headers'])))->not->toContain('pl:acme', 'pl:nope');
    $this->actingAs($manager);
    $pending = ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Цена: прайс acme'], ['A-1', '1']]), ['mode' => ImportMode::PricesStock, 'user_id' => $manager->id]);
    $page = Livewire::withQueryParams(['import' => $pending->id])->test(CreateImport::class)->assertOk();
    expect(array_keys($page->instance()->targetOptions()))->not->toContain('pl:acme')->toContain('price');

    $saved = $wizard->saveMapping($import->fresh(), $manager, null, [0 => 'sku', 1 => 'price', 2 => 'pl:acme'], ['mode' => 'prices_stock', 'category_separator' => '/', 'empty_cell_policy' => 'keep', 'photo_mode' => 'skip']);
    expect($saved->mapping)->not->toContain('pl:acme');
});

it('checks the right once more when a row is written (CP-11)', function (): void {
    Storage::fake('local');
    Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);
    PriceList::factory()->create(['code' => 'acme']);
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $import = ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Цена: прайс acme'], ['A-1', '70']]), [
        'mode' => ImportMode::PricesStock, 'user_id' => User::factory()->admin()->create()->id,
    ]);
    expect($import->mapping)->toContain('pl:acme');

    $import->update(['user_id' => staffWith(['imports.run'])->id]);
    ImportHarness::run($import->fresh());

    expect(PriceListItem::query()->count())->toBe(0);
});

it('lets only staff with price_lists.manage start an import whose mapping has price list columns (CP-11)', function (): void {
    Storage::fake('local');
    Product::factory()->create(['sku' => 'A-1', 'base_price' => '100.00']);
    PriceList::factory()->create(['code' => 'acme']);
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);
    $import = ImportHarness::analyzed(ImportFiles::csv([['Артикул', 'Цена: прайс acme'], ['A-1', '70']]), [
        'mode' => ImportMode::PricesStock, 'user_id' => User::factory()->admin()->create()->id,
    ]);

    // A colleague with the import rights only: the import stays analyzed.
    expect(fn () => app(ImportRunner::class)->start($import, staffWith(['imports.view', 'imports.run'])))
        ->toThrow(ImportRefusedException::class, __('b2b.price_lists.import.start_forbidden'))
        ->and($import->refresh()->status)->toBe(ImportStatus::Analyzed);

    app(ImportRunner::class)->start($import, staffWith(['imports.view', 'imports.run', 'price_lists.manage']));

    expect($import->refresh()->status)->toBe(ImportStatus::Queued);
});

it('has no price list columns while contract prices are off (CP-01)', function (): void {
    $settings = app(B2bSettings::class);
    $settings->contract_prices_enabled = false;
    $settings->save();

    expect(app(ColumnMapper::class)->autoMap(['Артикул', 'Цена: прайс acme']))->toBe([0 => 'sku', 1 => null]);
});

it('notifies the shop once, in queued jobs, before a list ends (CP-07, NF-175)', function (): void {
    Queue::fake();
    $notifications = app(NotificationSettings::class);
    $notifications->notify_shop_email = true;
    $notifications->notify_emails = ['owner@example.test'];
    $notifications->save();
    config(['app.timezone' => 'Europe/Moscow']);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 02:20:00', 'UTC'));
    $soon = PriceList::factory()->create(['name' => 'Скоро', 'valid_until' => '2027-01-15']);
    PriceList::factory()->create(['valid_until' => '2027-01-16']);
    PriceList::factory()->create(['valid_until' => '2026-12-31']);
    PriceList::factory()->create(['valid_until' => '2027-01-02', 'is_active' => false]);

    $this->artisan('shop:b2b')->expectsOutput(__('b2b.command.price_lists', ['count' => 1]))->assertSuccessful();
    $this->artisan('shop:b2b')->expectsOutput(__('b2b.command.price_lists', ['count' => 0]))->assertSuccessful();
    Queue::assertPushed(SendPriceListNotice::class, 1);
    expect($soon->fresh()->expiry_notified_at)->not->toBeNull();

    Mail::fake();
    app()->call([Queue::pushed(SendPriceListNotice::class)->first(), 'handle']);
    Mail::assertSent(PriceListExpiringMail::class, fn (PriceListExpiringMail $mail): bool => str_contains($mail->body, 'Скоро') && str_contains($mail->body, '15.01.2027'));

    // A new term is reminded of again.
    app(PriceListService::class)->update(User::factory()->admin()->create(), $soon->fresh(), ['valid_until' => '2027-01-10']);
    $this->artisan('shop:b2b')->expectsOutput(__('b2b.command.price_lists', ['count' => 1]));
    contractsOn(noticeDays: 0);
    PriceList::query()->update(['expiry_notified_at' => null]);
    $this->artisan('shop:b2b')->expectsOutput(__('b2b.command.price_lists', ['count' => 0]));
});

it('explains the price of a buyer with their list, and only to staff with the rights (CP-08)', function (): void {
    $product = gpProduct('100.00');
    $customer = makeCustomer();
    contractList([[$product, 1, '55.00']], $customer, ['name' => 'Договор В']);
    $this->actingAs(User::factory()->admin()->create());

    expect(app(ContractPriceExplanation::class)->lines($product, $customer->id))->toBe([__('b2b.price_lists.preview.line', ['name' => 'Договор В', 'price' => Money::format(5500)])])
        ->and(app(ContractPriceExplanation::class)->lines($product, makeCustomer()->id))->toBe([__('b2b.price_lists.preview.none')]);

    $this->actingAs(staffWith(['price_lists.view']));
    expect(app(ContractPriceExplanation::class)->lines($product, $customer->id))->toBe([]);
});

it('adds the demo price list on ten products and removes it with --fresh (NF-182)', function (): void {
    Artisan::call('shop:demo', ['--no-images' => true]);
    $list = PriceList::query()->where('code', DemoContractSeeder::CODE)->sole();

    expect($list->name)->toBe('Демо: договор')->and($list->items()->count())->toBe(10)
        ->and(Customer::query()->where('price_list_id', $list->id)->sole()->email)->toBe(DemoContractSeeder::EMAIL)
        ->and(app(B2bSettings::class)->contract_prices_enabled)->toBeTrue();

    Artisan::call('shop:demo', ['--fresh' => true, '--no-images' => true, '--limit' => 1]);
    expect(PriceList::query()->count())->toBe(0)->and(Customer::query()->where('email', DemoContractSeeder::EMAIL)->count())->toBe(0);
});
