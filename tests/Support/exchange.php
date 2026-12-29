<?php

declare(strict_types=1);

use App\Models\ExchangeSource;
use App\Models\Product;
use App\Services\Import\HostResolver;
use App\Services\Integrations\Exchange\ExchangePaths;
use App\Services\Integrations\Exchange\ExchangeRunner;
use App\Settings\IntegrationSettings;
use App\Settings\NotificationSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImportFiles;

/**
 * The exchange switched on: fake DNS, no real network, the queue runs inline, one e-mail address for the notices.
 *
 * @param  array<string, mixed>  $values
 * @param  array<string, list<string>>  $dns
 */
function exchangeOn(array $values = [], array $dns = []): IntegrationSettings
{
    Http::preventStrayRequests();
    Storage::fake('local');
    Mail::fake();
    app()->instance(HostResolver::class, new FakeHostResolver($dns));
    // Parallel processes must not share the exchange folders.
    app()->instance(ExchangePaths::class, new class extends ExchangePaths
    {
        public function root(): string
        {
            return exchangeTestRoot();
        }

        public function out(): string
        {
            return exchangeTestRoot().'-out';
        }
    });

    $notifications = app(NotificationSettings::class);
    $notifications->notify_shop_email = true;
    $notifications->notify_shop_telegram = false;
    $notifications->notify_emails = ['owner@example.test'];
    $notifications->save();

    $settings = app(IntegrationSettings::class);

    foreach (array_merge(['exchange_enabled' => true, 'exchange_import_enabled' => true, 'exchange_seen' => true], $values) as $name => $value) {
        $settings->{$name} = $value;
    }

    $settings->save();

    return $settings;
}

/** The columns of the usual file: «Артикул», «Остаток», «Цена». */
function exchangeMapping(): array
{
    return ['mapping' => [0 => 'sku', 1 => 'stock', 2 => 'price'], 'mapping_headers' => ['Артикул', 'Остаток', 'Цена']];
}

/**
 * A source that reads a CSV file by address.
 *
 * @param  array<string, mixed>  $attributes
 */
function csvSource(array $attributes = []): ExchangeSource
{
    $source = new ExchangeSource;
    $source->forceFill(array_merge([
        'name' => '1С: остатки',
        'code' => 'src-'.Str::lower(Str::random(8)),
        'kind' => 'url',
        'format' => 'csv',
        'url' => 'https://files.example.com/stock.csv',
        'url_host' => 'files.example.com',
        'schedule' => 'hourly',
    ], exchangeMapping(), $attributes))->save();

    return $source;
}

/**
 * @param  list<list<string|int>>  $rows
 * @param  list<string>  $header
 */
function csvBody(array $rows, array $header = ['Артикул', 'Остаток', 'Цена']): string
{
    return implode("\n", array_map(fn (array $row): string => implode(';', $row), [$header, ...$rows]))."\n";
}

/** A product of the catalog with a known stock and price. */
function exchangeProduct(string $sku, ?int $stock = 10, string $price = '100.00'): Product
{
    return Product::factory()->create(['sku' => $sku, 'stock_qty' => $stock, 'base_price' => $price]);
}

/** One look at the source, everything inline. */
function exchangeCheck(ExchangeSource $source): void
{
    app(ExchangeRunner::class)->check($source->id);
}

/** @param  list<list<string|int>>  $rows */
function xlsxBody(array $rows): string
{
    $path = ImportFiles::xlsx(['Товары' => [['Артикул', 'Остаток', 'Цена'], ...$rows]]);
    $body = (string) file_get_contents($path);
    unlink($path);

    return $body;
}

function exchangeTestRoot(): string
{
    return storage_path('framework/testing/exchange-'.(getenv('TEST_TOKEN') ?: '0'));
}

/** Remove the exchange folders and temporary files the tests made. */
function cleanExchangeFolders(): void
{
    File::deleteDirectory(exchangeTestRoot());
    File::deleteDirectory(exchangeTestRoot().'-out');
}

/** The order export switched on, beside the exchange. */
function ordersOn(array $values = []): IntegrationSettings
{
    return exchangeOn(array_merge(['exchange_import_enabled' => false, 'exchange_orders_enabled' => true], $values));
}

/** @return list<list<string>> the rows of an .xlsx file, the header first */
function xlsxRows(string $path): array
{
    return SimpleExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()
        ->map(fn (array $row): array => array_map(fn (mixed $value): string => (string) $value, array_values($row)))->all();
}

/**
 * The documents of a CommerceML file as arrays.
 *
 * @return list<array{number: string, total: string, lines: list<array{sku: string, total: string, qty: string}>, requisites: array<string, string>, buyer: string}>
 */
function commerceMlDocuments(string $xml): array
{
    $document = new DOMDocument;
    expect($document->loadXML($xml))->toBeTrue();
    $xpath = new DOMXPath($document);
    // libxml's XPath refuses some Cyrillic attribute names: read the attribute from the DOM.
    expect($document->documentElement?->getAttribute('ВерсияСхемы'))->toBe('2.08');
    $text = fn (string $path, DOMNode $node): string => (string) $xpath->evaluate('string('.$path.')', $node);
    $found = [];

    foreach ($xpath->query('/КоммерческаяИнформация/Документ') as $node) {
        foreach (['Ид', 'Номер', 'Дата', 'Время', 'ХозОперация', 'Роль', 'Валюта', 'Курс', 'Сумма', 'Контрагенты/Контрагент', 'ЗначенияРеквизитов'] as $element) {
            expect($xpath->query($element, $node)->length)->toBe(1, $element);
        }

        $lines = [];

        foreach ($xpath->query('Товары/Товар', $node) as $line) {
            $lines[] = ['sku' => $text('Артикул', $line), 'total' => $text('Сумма', $line), 'qty' => $text('Количество', $line)];
        }

        $requisites = [];

        foreach ($xpath->query('ЗначенияРеквизитов/ЗначениеРеквизита', $node) as $requisite) {
            $requisites[$text('Наименование', $requisite)] = $text('Значение', $requisite);
        }

        $found[] = [
            'number' => $text('Номер', $node), 'total' => $text('Сумма', $node), 'lines' => $lines,
            'requisites' => $requisites, 'buyer' => $text('Контрагенты/Контрагент/Наименование', $node),
        ];
    }

    return $found;
}
