<?php

declare(strict_types=1);

use App\Enums\ExchangeRunState;
use App\Enums\ImportStatus;
use App\Exceptions\ExchangeFileException;
use App\Filament\Resources\Imports\Pages\CreateImport;
use App\Models\ExchangeRun;
use App\Models\Import;
use App\Models\ProductPriceTier;
use App\Models\User;
use App\Services\Cart\QuickOrderFile;
use App\Services\Integrations\Exchange\CommerceMlConverter;
use App\Services\Integrations\Exchange\ExchangeSources;
use App\Support\Money;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

afterEach(fn () => cleanExchangeFolders());

function offersXml(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/exchange/offers.xml'));
}

/** @return list<string> the lines of the converted file */
function convertOffers(string $xml): array
{
    $source = tempnam(sys_get_temp_dir(), 'cml');
    $target = $source.'.csv';
    file_put_contents($source, $xml);

    try {
        app(CommerceMlConverter::class)->convert($source, $target);

        return file($target, FILE_IGNORE_NEW_LINES);
    } finally {
        @unlink($source);
        @unlink($target);
    }
}

it('turns offers into rows with a column per price type and sums the stores (IX-07)', function (): void {
    exchangeOn();

    expect(convertOffers(offersXml()))->toBe([
        'Артикул;Остаток;"Тип цены: Розничная";"Тип цены: Оптовая"',
        'A-1;5;120.00;90',
        'A-2;6;100;',
        'A-3;1;"10 USD";',
    ]);
});

it('refuses unsafe or foreign XML (IX-07, NF-177)', function (string $xml, string $reason): void {
    exchangeOn();

    try {
        convertOffers($xml);
        $this->fail('Accepted');
    } catch (ExchangeFileException $e) {
        expect($e->reason)->toBe($reason);
    }
})->with([
    'a DOCTYPE with an external entity' => [
        fn () => str_replace('?>', '?><!DOCTYPE x [<!ENTITY secret SYSTEM "file:///etc/passwd">]>', offersXml()), 'doctype',
    ],
    'a plain DOCTYPE' => [fn () => str_replace('?>', '?><!DOCTYPE КоммерческаяИнформация>', offersXml()), 'doctype'],
    'the catalog file' => [fn () => '<?xml version="1.0"?><КоммерческаяИнформация ВерсияСхемы="2.08"><Каталог/></КоммерческаяИнформация>', 'not_offers'],
    'another document' => [fn () => '<?xml version="1.0"?><root/>', 'not_offers'],
    'an old version' => [fn () => str_replace('2.08', '2.03', offersXml()), 'version'],
    'a broken file' => [fn () => mb_substr(offersXml(), 0, 900), 'xml'],
    'too deep' => [fn () => '<?xml version="1.0"?><КоммерческаяИнформация ВерсияСхемы="2.08">'.str_repeat('<a>', 40).str_repeat('</a>', 40).'</КоммерческаяИнформация>', 'xml'],
]);

it('maps the price types on the sample and then imports retail and group prices (IX-02, IX-07)', function (): void {
    exchangeOn(['exchange_max_error_percent' => 50]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $first = exchangeProduct('A-1', 1, '100.00');
    $second = exchangeProduct('A-2', 1, '100.00');
    $third = exchangeProduct('A-3', 1, '100.00');
    $source = csvSource(['format' => 'commerceml', 'mapping' => null, 'mapping_headers' => null]);
    Http::fake(fn () => Http::response(offersXml()));

    $sample = app(ExchangeSources::class)->sample($admin, $source);
    Livewire::withQueryParams(['import' => $sample->id])->test(CreateImport::class)
        ->assertSee('Тип цены: Оптовая')
        ->set('mapping', [0 => 'sku', 1 => 'stock', 2 => 'price', 3 => 'gp:opt'])
        ->call('saveMapping')
        ->assertHasNoErrors();

    $source->refresh();
    expect($source->mapping_headers)->toBe(['Артикул', 'Остаток', 'Тип цены: Розничная', 'Тип цены: Оптовая'])
        ->and(Import::query()->count())->toBe(0);

    exchangeCheck($source);

    $import = Import::query()->sole();
    expect($import->status)->toBe(ImportStatus::CompletedWithErrors)
        ->and($first->refresh()->stock_qty)->toBe(5)
        ->and((string) $first->base_price)->toBe('120.00')
        ->and((string) ProductPriceTier::query()->where('product_id', $first->id)->sole()->price)->toBe('90.00')
        ->and($second->refresh()->stock_qty)->toBe(6)
        // Another currency is an error of its row.
        ->and($third->refresh()->stock_qty)->toBe(1)
        ->and($import->error_count)->toBe(1)
        ->and(ExchangeRun::query()->sole()->state)->toBe(ExchangeRunState::Done);
});

it('halts an offers file without offers and keeps the data (IX-06 а)', function (): void {
    exchangeOn();
    $source = csvSource(['format' => 'commerceml', 'mapping' => [0 => 'sku'], 'mapping_headers' => ['Артикул']]);
    Http::fake(fn () => Http::response('<?xml version="1.0"?><КоммерческаяИнформация ВерсияСхемы="2.10"><ПакетПредложений><Предложения/></ПакетПредложений></КоммерческаяИнформация>'));

    exchangeCheck($source);

    expect(Import::query()->sole()->analysis['exchange']['halt'])->toBe('no_rows');
});

it('reads the sample offers.xml of examples/exchange: stocks and two price types (IX-13)', function (): void {
    exchangeOn();

    expect(convertOffers((string) file_get_contents(base_path('examples/exchange/offers.xml'))))->toBe([
        'Артикул;Остаток;"Тип цены: Розничная";"Тип цены: Опт"',
        'A-1;5;120.00;90.00',
        'A-2;6;100.00;80.00',
    ]);
});

it('keeps the sample order export of examples/exchange consistent (IX-08, NF-182)', function (): void {
    $document = commerceMlDocuments((string) file_get_contents(base_path('examples/exchange/orders.xml')))[0];
    $sum = array_sum(array_map(fn (array $line): int => Money::fromRubles($line['total']), $document['lines']));

    expect($sum)->toBe(Money::fromRubles($document['total']))->and($document['buyer'])->toBe('Розничный покупатель');
});

it('reads the sample table of examples/exchange with the usual columns (NF-182)', function (): void {
    expect(xlsxRows(base_path('examples/exchange/stock-and-prices.xlsx'))[0])->toBe(['Артикул', 'Остаток', 'Цена']);
});

it('reads the sample quick order of examples/exchange with the parser of the upload (NF-182, QO-03)', function (): void {
    $path = base_path('examples/exchange/quick-order.xlsx');
    $file = app(QuickOrderFile::class);
    $file->assertSafe($path);

    $rows = array_map(fn (array $row): array => [$row['sku'], $row['qty'], $row['bad']], iterator_to_array($file->rows($path), false));

    expect(xlsxRows($path)[0])->toBe([__('b2b.quick.columns.sku'), __('b2b.quick.columns.qty')])
        ->and($rows)->toBe([['DEMO-0002', 2, false], ['DEMO-0003', 10, false], ['DEMO-0004', 1, false]]);
});
