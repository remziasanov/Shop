<?php

declare(strict_types=1);

use App\Services\Bundles\BundleAllocator;
use App\Services\Bundles\CartDemand;

it('splits the example of BN-33 to the kopeck', function (): void {
    $shares = (new BundleAllocator)->allocate(200000, [['base' => 129000, 'units' => 1], ['base' => 128000, 'units' => 2], ['base' => 18000, 'units' => 1]]);

    expect($shares)->toBe([93818, 93091, 13091]);
});

it('splits the amounts of scenario 47', function (): void {
    expect((new BundleAllocator)->allocate(495000, [['base' => 129000, 'units' => 1], ['base' => 128000, 'units' => 2], ['base' => 18000, 'units' => 1]]))
        ->toBe([232200, 230400, 32400]);
});

it('always adds up to the total on random data (BN-33)', function (): void {
    mt_srand(33);
    $allocator = new BundleAllocator;

    for ($run = 0; $run < 500; $run++) {
        $parts = [];

        for ($i = 0, $count = mt_rand(1, 20); $i < $count; $i++) {
            $parts[] = ['base' => mt_rand(0, 9) === 0 ? 0 : mt_rand(0, 99_999_999), 'units' => mt_rand(1, 99)];
        }

        $total = mt_rand(0, 999_999_999);
        $shares = $allocator->allocate($total, $parts);

        expect(array_sum($shares))->toBe($total)->and(min($shares))->toBeGreaterThanOrEqual(0);
    }
});

it('splits by pieces when every base is zero and gives ties to the earlier part', function (): void {
    expect((new BundleAllocator)->allocate(100, [['base' => 0, 'units' => 1], ['base' => 0, 'units' => 3]]))->toBe([25, 75])
        ->and((new BundleAllocator)->allocate(1, [['base' => 5, 'units' => 1], ['base' => 5, 'units' => 1]]))->toBe([1, 0]);
});

it('serves the rows of a shared unit in the order they were added (BN-28)', function (): void {
    // Two sets take 4 of 7 packs; the separate row of 4 gets 3.
    $short = (new CartDemand)->shortages(
        [['id' => 1, 'qty' => 2, 'uses' => ['p:1' => 2, 'p:2' => 1]], ['id' => 2, 'qty' => 4, 'uses' => ['p:1' => 1]]],
        ['p:1' => ['available' => 7, 'name' => 'Кофе'], 'p:2' => ['available' => 9, 'name' => 'Ложка']],
    );

    expect($short)->toBe([2 => ['limit' => 3, 'unit' => 'Кофе']]);

    // A row that is too big on its own shares nothing: the ordinary limit already says so.
    expect((new CartDemand)->shortages([['id' => 1, 'qty' => 9, 'uses' => ['p:1' => 1]]], ['p:1' => ['available' => 7, 'name' => 'Кофе']]))->toBe([]);
});
