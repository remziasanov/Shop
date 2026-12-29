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
}
