<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * DS-26: two checkouts with an automatic discount and a promo code in two PHP processes (MySQL only; SQLite ignores FOR
 * UPDATE). The first keeps its transaction open with the product lock; the second waits and computes the same amounts.
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('keeps the sums of two parallel checkouts with an automatic discount and a promo code (DS-15, PM-11)', function (?int $limit, string $expected): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    discountsOn();
    $product = sellable(['base_price' => '1000.00', 'stock_qty' => 10]);
    discountRule(['value' => '10.00', 'combines_with_promo' => true]);
    $code = PromoCode::factory()->create(['code' => 'PAIR', 'value' => '10', 'usage_limit' => $limit]);
    $first = promoCart($product, 2, 'PAIR');
    $second = promoCart($product, 2, 'PAIR');

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    $order = promoCheckout($first);

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'checkout', (string) $second->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    $orders = Order::query()->get();
    expect($child->getOutput())->toBe($expected)
        ->and($orders)->toHaveCount($expected === 'OK' ? 2 : 1)
        // 2 000 − 200 (auto) − 180 (10 % of the remainder).
        ->and($orders->pluck('total')->unique()->values()->all())->toBe(['1620.00'])
        ->and($orders->pluck('auto_discount')->unique()->values()->all())->toBe(['200.00'])
        ->and(OrderDiscount::query()->count())->toBe($orders->count())
        ->and(PromoRedemption::query()->count())->toBe($orders->count())
        ->and(PromoCode::query()->find($code->id)->usage_count)->toBe($orders->count())
        ->and(Product::query()->find($product->id)->stock_qty)->toBe(10 - 2 * $orders->count())
        ->and($order->refresh()->auto_discount)->toBe('200.00');
})->with([
    'both succeed' => [null, 'OK'],
    'the last use of the code' => [1, 'EXHAUSTED'],
])->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
