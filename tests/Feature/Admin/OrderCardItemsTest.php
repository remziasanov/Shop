<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\Pages\ViewOrder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/payments.php';

it('renders the order card with 300 positions in as many queries as with 10', function (): void {
    $this->actingAs(returnAdmin());
    $order = fn (int $count) => soldOrder(array_map(fn (): array => [sellable(), 1, '10.00'], range(1, $count)));
    $queries = function (string $uuid): int {
        // The first render fills the request and settings caches; only the second one is compared.
        Livewire::test(ViewOrder::class, ['record' => $uuid])->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ViewOrder::class, ['record' => $uuid])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $small = $queries($order(10)->uuid);
    $large = $queries($order(300)->uuid);

    expect($large)->toBe($small)->and($large)->toBeLessThanOrEqual(20);
});
