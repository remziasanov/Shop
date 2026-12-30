<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Models\IndexNowUrl;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Integrations\Api\ApiWriteBudget;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use App\Settings\MarketingSettings;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function (): void {
    apiOn();
    [$this->apiToken, $this->token] = apiToken([ApiAbility::StockRead, ApiAbility::StockWrite]);
});

function putStock(array $items, array $headers = []): TestResponse
{
    return apiCall(test(), 'PUT', 'stock', test()->token, ['items' => $items], $headers);
}

it('writes absolute values through StockService with a journal line «API: …» (API-07, API-09)', function (): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'stock_qty' => 5, 'reserved_qty' => 3]);
    $version = CatalogVersion::current();

    putStock([['sku' => 'A-1', 'stock' => 2]])->assertOk()->assertExactJson(['items' => [['sku' => 'A-1', 'result' => 'ok']]]);

    $movement = StockMovement::query()->where('product_id', $product->id)->sole();
    expect($product->fresh()->stock_qty)->toBe(2)
        // Below the reserve: accepted, nothing available, the reserve stays.
        ->and($product->fresh()->reserved_qty)->toBe(3)
        ->and($movement->reason)->toBe(StockMovementReason::Api)
        ->and($movement->source_type)->toBe(StockDocumentType::Api)
        ->and($movement->source_id)->toBe($this->apiToken->id)
        ->and($movement->comment)->toBe('API: Склад')
        ->and($movement->documentTitle())->toBe('API: Склад')
        ->and(CatalogVersion::current())->not->toBe($version);

    apiCall($this, 'GET', 'stock?sku=A-1', $this->token)->assertJsonPath('items.0.stock', 2)
        ->assertJsonPath('items.0.reserved', 3)->assertJsonPath('items.0.available', 0)->assertJsonPath('items.0.tracked', true);
});

it('shows «API: token name» in the stock journal for several rows (API-08)', function (): void {
    Product::factory()->create(['sku' => 'A-1', 'stock_qty' => 5]);
    Product::factory()->create(['sku' => 'A-2', 'stock_qty' => 5]);
    putStock([['sku' => 'A-1', 'stock' => 2], ['sku' => 'A-2', 'stock' => 3]])->assertOk();

    $this->actingAs(User::factory()->admin()->create());
    $warehouse = app(WarehouseSettings::class);
    $warehouse->journal_enabled = true;
    $warehouse->save();

    Livewire::test(ListStockMovements::class)
        ->assertOk()
        ->assertCanSeeTableRecords(StockMovement::query()->where('source_type', StockDocumentType::Api)->get())
        ->assertSee('API: Склад');
});

it('answers each row on its own (API-07)', function (): void {
    Product::factory()->create(['sku' => 'SAME', 'stock_qty' => 4]);
    Product::factory()->create(['sku' => 'NOTRACK', 'stock_qty' => null]);
    Product::factory()->create(['sku' => 'GONE', 'stock_qty' => 1])->delete();
    Product::factory()->bundle()->create(['sku' => 'SET']);
    $size = optionWith('Размер', ['S', 'M']);
    $card = variantCard(['sku' => 'CARD'], $size);
    $variant = variantOf($card, [$size->values[0]], ['sku' => 'VAR', 'stock_qty' => 1]);

    $rows = [
        ['sku' => 'SAME', 'stock' => 4],
        ['sku' => 'NOTRACK', 'stock' => 1],
        ['sku' => 'GONE', 'stock' => 2],
        ['sku' => 'MISSING', 'stock' => 1],
        ['sku' => 'SET', 'stock' => 1],
        ['sku' => 'CARD', 'stock' => 1],
        ['sku' => 'VAR', 'stock' => 7],
        ['sku' => 'SAME', 'delta' => 1],
        ['sku' => 'SAME', 'stock' => 1, 'delta' => 1],
        ['sku' => 'SAME', 'stock' => -1],
        ['sku' => 'SAME', 'stock' => 1000000],
        ['sku' => 'SAME', 'stock' => 1.5],
        ['sku' => 'SAME', 'stock' => '7'],
        ['stock' => 7],
    ];

    $results = array_column(putStock($rows)->assertOk()->json('items'), 'result');

    expect($results)->toBe(['unchanged', 'not_tracked', 'not_found', 'not_found', 'is_bundle', 'is_card', 'ok', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid'])
        ->and(ProductVariant::query()->find($variant->id)->stock_qty)->toBe(7)
        ->and(Product::query()->find($card->id)->stock_qty)->toBe(7)
        ->and(Product::query()->where('sku', 'SAME')->value('stock_qty'))->toBe(4)
        ->and(Product::query()->where('sku', 'NOTRACK')->value('stock_qty'))->toBeNull();
});

it('rejects a body that is not a list of at most 200 items (API-07, API-11)', function (): void {
    apiCall($this, 'PUT', 'stock', $this->token, '{oops')->assertStatus(400)->assertJsonPath('error.code', 'invalid_json');
    apiCall($this, 'PUT', 'stock', $this->token, ['rows' => []])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['items']]]);
    putStock([])->assertStatus(422);
    putStock(array_fill(0, 201, ['sku' => 'A', 'stock' => 1]))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('accepts one write request of a token at a time (API-07)', function (): void {
    $lock = Cache::lock('api-write:'.$this->apiToken->id, 60);
    expect($lock->get())->toBeTrue();

    putStock([['sku' => 'A', 'stock' => 1]])->assertStatus(429)->assertJsonPath('error.code', 'write_in_progress')->assertHeader('Retry-After');
    $lock->release();
    putStock([['sku' => 'A', 'stock' => 1]])->assertOk();
});

it('costs per row what setStock() costs plus the lock of the pre-checks, over a fixed cost (NF-176, API-07)', function (): void {
    $this->travelTo('2027-02-01 10:00:00');
    Product::factory()->count(10)->sequence(fn ($sequence): array => ['sku' => 'Q-'.$sequence->index, 'stock_qty' => 50])->create();
    $count = function (Closure $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $value = 40;
    $write = function (int $rows) use (&$value, $count): int {
        $value--;
        $items = array_map(fn (int $i): array => ['sku' => 'Q-'.$i, 'stock' => $value], range(0, $rows - 1));

        return $count(fn () => putStock($items, ['Idempotency-Key' => 'n-'.$value])->assertOk()->assertJsonPath('items.0.result', 'ok'));
    };
    // The first request also marks the token as used and loads what is read once.
    $write(1);

    $context = new StockContext(reason: StockMovementReason::Api, actor: StatusChangeSource::Api, documentType: StockDocumentType::Api,
        documentId: $this->apiToken->id, documentNumber: $this->apiToken->name);
    $unit = Product::query()->where('sku', 'Q-9')->sole();
    $alone = $count(fn () => app(StockService::class)->setStock($unit, 7, $context));

    [$one, $five, $ten] = [$write(1), $write(5), $write(10)];
    $perRow = $alone + 1;
    $fixed = $one - $perRow;

    expect($five)->toBe($fixed + 5 * $perRow)
        ->and($ten)->toBe($fixed + 10 * $perRow);
});

it('stops after the time budget and says the rest was not processed (API-10)', function (): void {
    $product = Product::factory()->create(['sku' => 'A-1', 'stock_qty' => 5]);
    app()->bind(ApiWriteBudget::class, fn () => new ApiWriteBudget(0));

    putStock([['sku' => 'A-1', 'stock' => 1]])->assertOk()->assertExactJson(['items' => [], 'rest' => 'not_processed']);

    expect($product->fresh()->stock_qty)->toBe(5);
});

it('queues the changed products for IndexNow, as an import does (API-09)', function (): void {
    $marketing = app(MarketingSettings::class);
    $marketing->indexnow_enabled = true;
    $marketing->save();
    $product = Product::factory()->create(['sku' => 'A-1', 'stock_qty' => 5]);
    IndexNowUrl::query()->delete();

    putStock([['sku' => 'A-1', 'stock' => 1]])->assertOk();

    expect(IndexNowUrl::query()->pluck('path')->implode(' '))->toContain($product->slug);
});

it('lists the units by sku or by pages, products then variants, without bundles and cards (API-07)', function (): void {
    $product = Product::factory()->create(['sku' => 'P-1']);
    Product::factory()->bundle()->create(['sku' => 'SET']);
    Product::factory()->create(['sku' => 'DEAD'])->delete();
    $size = optionWith('Размер', ['S']);
    $card = variantCard(['sku' => 'CARD'], $size);
    variantOf($card, [$size->values[0]], ['sku' => 'V-1']);
    Product::factory()->create(['sku' => 'P-2', 'stock_qty' => null]);

    $skus = [];
    $cursor = null;

    do {
        $response = apiCall($this, 'GET', 'stock?limit=1'.($cursor === null ? '' : '&cursor='.$cursor), $this->token)->assertOk();
        array_push($skus, ...array_column($response->json('items'), 'sku'));
        $cursor = $response->json('next_cursor');
    } while ($cursor !== null);

    expect($skus)->toBe(['P-1', 'P-2', 'V-1']);
    expect(array_column(apiCall($this, 'GET', 'stock?sku=V-1,SET,CARD,DEAD,P-2', $this->token)->json('items'), 'sku'))->toBe(['V-1', 'P-2']);
    apiCall($this, 'GET', 'stock?sku='.implode(',', range(1, 101)), $this->token)->assertStatus(422);
    apiCall($this, 'GET', 'stock?cursor=abc', $this->token)->assertStatus(422);
});

it('finds an article whatever its case, on every database (API-07)', function (): void {
    $product = Product::factory()->create(['sku' => 'Ab-12', 'stock_qty' => 5]);
    Product::factory()->create(['sku' => 'АРТ-7', 'stock_qty' => 1]);

    apiCall($this, 'GET', 'stock?sku=aB-12,'.rawurlencode('АРТ-7'), $this->token)
        ->assertOk()->assertJsonPath('items.0.sku', 'Ab-12')->assertJsonPath('items.1.sku', 'АРТ-7');
    putStock([['sku' => 'AB-12', 'stock' => 8]])->assertOk()->assertExactJson(['items' => [['sku' => 'AB-12', 'result' => 'ok']]]);
    expect($product->refresh()->stock_qty)->toBe(8);
});
