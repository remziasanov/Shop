<?php

declare(strict_types=1);

use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Models\Import;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeSources;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

afterEach(fn () => cleanExchangeFolders());

// CP-11, IX-07: a price type of CommerceML assigned to a price list, loaded by the automatic import.
it('writes price list rows from a CommerceML price type and skips a jump of the price (CP-11, IX-06)', function (): void {
    contractsOn();
    exchangeOn(['exchange_max_error_percent' => 80, 'exchange_max_price_change_percent' => 50]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $first = exchangeProduct('A-1', 1, '100.00');
    $second = exchangeProduct('A-2', 1, '100.00');
    exchangeProduct('A-3', 1, '100.00');
    $list = PriceList::factory()->create(['code' => 'acme']);
    // The row of A-1 is 30: a jump to 90 is over the limit and its row is skipped.
    PriceListItem::factory()->create(['price_list_id' => $list->id, 'product_id' => $first->id, 'price' => '30.00']);
    $source = csvSource(['format' => 'commerceml', 'mapping' => null, 'mapping_headers' => null]);
    $xml = (string) file_get_contents(base_path('tests/Fixtures/exchange/offers.xml'));
    Http::fake(fn () => Http::response($xml));

    $sample = app(ExchangeSources::class)->sample($admin, $source);
    Livewire::withQueryParams(['import' => $sample->id])->test(CreateImport::class)
        ->set('mapping', [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'pl:acme'])
        ->call('saveMapping')
        ->assertHasNoErrors();
    exchangeCheck($source->refresh());

    expect(Import::query()->sole()->error_count)->toBe(1)
        ->and(PriceListItem::query()->where('product_id', $first->id)->value('price'))->toEqual('30.00')
        ->and($first->refresh()->stock_qty)->toBe(1)
        ->and(PriceListItem::query()->where('product_id', $second->id)->count())->toBe(0);
});

it('saves a source mapping with price list columns only for staff with price_lists.manage (CP-11)', function (): void {
    contractsOn();
    exchangeOn();
    $staff = staffWith(['exchange.manage', 'imports.view', 'imports.run']);
    $this->actingAs($staff);
    exchangeProduct('A-1', 1, '100.00');
    PriceList::factory()->create(['code' => 'acme']);
    $source = csvSource(['mapping' => null, 'mapping_headers' => null]);
    Http::fake(fn () => Http::response(csvBody([['A-1', 1, 100, 70]], ['Артикул', 'Остаток', 'Цена', 'Цена: прайс acme'])));

    $sample = app(ExchangeSources::class)->sample($staff, $source);
    Livewire::withQueryParams(['import' => $sample->id])->test(CreateImport::class)
        ->set('mapping', [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'pl:acme'])
        ->call('saveMapping')
        ->assertHasErrors(['mapping']);
    expect($source->refresh()->mapping)->toBeNull();

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $sample = app(ExchangeSources::class)->sample($admin, $source);
    app(ExchangeSources::class)->saveMapping($admin, $sample, $sample->sheet, [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'pl:acme']);
    expect($source->refresh()->options['price_list_columns'] ?? null)->toBeTrue();

    // Another address would feed the price list: the same right is asked.
    $data = ['name' => $source->name, 'kind' => 'url', 'format' => 'csv', 'url' => 'https://files.example.com/other.csv'];
    expect(fn () => app(ExchangeSources::class)->update($staff, $source, $data))->toThrow(ValidationException::class);

    // «Очищать» would delete the price list rows on blank cells: the same right is asked.
    $data = ['name' => $source->name, 'kind' => 'url', 'format' => 'csv', 'empty_cell_policy' => 'clear'];
    expect(fn () => app(ExchangeSources::class)->update($staff, $source, $data))->toThrow(ValidationException::class)
        ->and($source->refresh()->options['empty_cell_policy'] ?? 'keep')->not->toBe('clear');
    app(ExchangeSources::class)->update($admin, $source, $data);
    expect($source->refresh()->options['empty_cell_policy'])->toBe('clear');
});

it('loads price list columns of an automatic import only for a mapping saved with the right (CP-11, IX-06)', function (bool $saved, array $prices): void {
    contractsOn();
    exchangeOn();
    $product = exchangeProduct('A-1', 1, '100.00');
    PriceList::factory()->create(['code' => 'acme']);
    $source = csvSource([
        'mapping' => [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'pl:acme'],
        'mapping_headers' => ['Артикул', 'Остаток', 'Цена', 'Цена: прайс acme'],
        'options' => $saved ? ['price_list_columns' => true] : [],
    ]);
    Http::fake(fn () => Http::response(csvBody([['A-1', 5, 100, 70]], ['Артикул', 'Остаток', 'Цена', 'Цена: прайс acme'])));

    exchangeCheck($source);

    expect($product->refresh()->stock_qty)->toBe(5)
        ->and(PriceListItem::query()->pluck('price')->all())->toBe($prices);
})->with([
    'saved with the right' => [true, ['70.00']],
    'saved without it' => [false, []],
]);
