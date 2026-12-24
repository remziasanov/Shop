<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';

use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Services\Reviews\ReviewModeration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * RV-15: two PHP processes publish two reviews of one product at once (SQLite ignores FOR UPDATE).
 */
beforeEach(function (): void {
    $this->committedFixtures = false;
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

it('counts both of two parallel publications (RV-15)', function (): void {
    reviewsOn();
    $product = sellable();
    $admin = User::factory()->admin()->create();
    $first = Review::factory()->create(['product_id' => $product->id, 'rating' => 5]);
    $second = Review::factory()->create(['product_id' => $product->id, 'rating' => 3]);

    DB::commit();
    $this->committedFixtures = true;

    DB::beginTransaction();
    app(ReviewModeration::class)->publish($first, $admin);

    $child = new Process([PHP_BINARY, base_path('tests/Support/review_worker.php'), (string) $second->id, (string) $admin->id], base_path());
    $child->setTimeout(60);
    $child->start();
    usleep(1_500_000);

    // The child waits for the product row locked by this transaction.
    expect($child->isRunning())->toBeTrue();

    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK');
    $product = Product::query()->findOrFail($product->id);
    expect($product->reviews_count)->toBe(2)->and($product->rating_sum)->toBe(8);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');
