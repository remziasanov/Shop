<?php

declare(strict_types=1);

require_once __DIR__.'/../../Stock/Support.php';
require_once __DIR__.'/../../../Support/home.php';

use App\Mail\BackInStockMail;
use App\Models\Page;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Marketing\AvailablePositions;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
 * CP-05: a viewer with a price list has cached fragments of their own, and messages carry the recipient's price.
 */

beforeEach(function (): void {
    Cache::flush();
    $this->withoutVite();
    contractsOn();
    sales(['stock_tracking' => true, 'allow_backorder' => false]);
});

/** A page of the viewer as a new request: «guest» or a customer. */
function viewerPage(object $test, ?object $customer, string $url): TestResponse
{
    Auth::guard('customer')->logout();
    $test->flushSession();
    resetFormGuard();

    if ($customer !== null) {
        signInCustomer($test, $customer);
    }

    nextRequest();
    app(ViewerContext::class)->beginRequest();

    return $test->get($url)->assertOk();
}

it('keeps the cached fragments of a contract viewer to that viewer (CP-05)', function (string $url): void {
    $product = sellable(['name' => 'Лампа', 'base_price' => '1000.00', 'stock_qty' => 10]);
    $block = homeBlock('products', ['source' => 'manual', 'product_ids' => [$product->id], 'limit' => 4, 'sort' => 'default']);
    storeHomeBlocks([$block]);
    Page::factory()->create(['slug' => 'akcii', 'blocks' => [$block], 'is_active' => true]);
    $anna = makeCustomer();
    $boris = makeCustomer();
    $list = contractList([[$product, 1, '512.00']], $anna);
    $has = fn (TestResponse $response, int $kopecks): bool => str_contains(homeMain($response), Money::format($kopecks));

    // The contract viewer warms the cache first.
    expect($has(viewerPage($this, $anna, $url), 51_200))->toBeTrue()
        ->and($has(viewerPage($this, $boris, $url), 51_200))->toBeFalse()
        ->and($has(viewerPage($this, null, $url), 51_200))->toBeFalse()
        ->and($has(viewerPage($this, null, $url), 100_000))->toBeTrue();

    // A change of a row shows at once.
    app(PriceListService::class)->setRow(User::factory()->admin()->create(), $list, $product->id, null, 1, '498');
    expect($has(viewerPage($this, $anna, $url), 49_800))->toBeTrue()
        ->and($has(viewerPage($this, $anna, $url), 51_200))->toBeFalse();

    // An expired list falls back to the ordinary price.
    $list->forceFill(['valid_until' => now()->subDays(2)->toDateString()])->save();
    expect($has(viewerPage($this, $anna, $url), 49_800))->toBeFalse()
        ->and($has(viewerPage($this, $anna, $url), 100_000))->toBeTrue();
})->with(['home' => ['/'], 'page blocks' => ['/page/akcii']]);

it('prices a marketing message by the list of its recipient only (CP-05)', function (): void {
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 10]);
    [$anna, $boris, $guest] = [makeCustomer(), makeCustomer(), makeCustomer()];
    contractList([[$product, 1, '512.00']], $anna);
    contractList([[$product, 1, '640.00']], $boris);
    $price = fn (object $customer): string => app(AvailablePositions::class)->ofProducts([$product->id], $customer)[0]['price'];

    expect([$price($anna), $price($boris), $price($guest), $price($anna)])
        ->toBe([Money::format(51_200), Money::format(64_000), Money::format(100_000), Money::format(51_200)]);
});

it('prices a back-in-stock message by the list of its recipient only (CP-05)', function (): void {
    Mail::fake();
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 10]);
    $anna = makeCustomer(['email' => 'anna@example.com']);
    $boris = makeCustomer(['email' => 'boris@example.com']);
    contractList([[$product, 1, '512.00']], $anna);
    bisRequest($product, ['customer_id' => $anna->id, 'email' => $anna->email]);
    bisRequest($product, ['customer_id' => $boris->id, 'email' => $boris->email]);
    bisRequest($product, ['email' => 'guest@example.com']);

    expect(bisSweep())->toBe(3);

    $prices = Mail::queued(BackInStockMail::class)->mapWithKeys(fn (BackInStockMail $mail): array => [$mail->to[0]['address'] => $mail->price])->all();
    expect($prices['anna@example.com'])->toBe(Money::format(51_200))
        ->and($prices['boris@example.com'])->toBe(Money::format(100_000))
        ->and($prices['guest@example.com'])->toBe(Money::format(100_000));
});
