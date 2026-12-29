<?php

declare(strict_types=1);

use App\Enums\ContractPriceMode;
use App\Enums\PriceSource;
use App\Enums\QuickOrderUploadStatus;
use App\Jobs\ProcessQuickOrderFile;
use App\Livewire\Storefront\QuickOrder;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\QuickOrderUpload;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderUploads;
use App\Services\Pricing\PriceResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * QO-08 with CP-05: the preview of the quick order shows the price the cart will charge for a contract price list.
 */

beforeEach(function (): void {
    quickOrderOn();
    contractsOn();
    sales(['min_order_amount' => 0]);
    Storage::fake('local');
});

/**
 * A buyer of a group with its own tier and a price list: one row from 1 piece, one from 5 pieces.
 *
 * @return array{customer: Customer, products: list<Product>}
 */
function contractBuyer(): array
{
    $group = CustomerGroup::factory()->create();
    $products = Product::factory()->count(3)->inCategory(Category::factory()->create())
        ->create(['stock_qty' => 100, 'base_price' => '100.00'])->all();
    gpTier($products[0], $group, 1, '90.00');
    gpTier($products[2], $group, 1, '80.00');
    $customer = quickCustomer(['customer_group_id' => $group->id]);
    contractList([[$products[0], 1, '70.00'], [$products[1], 1, '60.00'], [$products[1], 5, '40.00']], $customer);
    app(ViewerContext::class)->beginRequest();

    return ['customer' => $customer, 'products' => $products];
}

/** @return array<int, int> unit price in kopecks of every cart row by product */
function cartUnitPrices(): array
{
    $viewer = app(ViewerContext::class);
    $prices = [];

    foreach (CartItem::query()->with('product')->get() as $item) {
        $prices[$item->product_id] = app(PriceResolver::class)->resolve($item->product, $viewer->group(), $item->qty)->unitPrice;
    }

    return $prices;
}

it('previews the price of the price list that the cart charges (QO-08, CP-05)', function (ContractPriceMode $mode): void {
    contractsOn($mode);
    ['products' => [$first, $second, $third]] = contractBuyer();
    $carts = app(CartService::class);
    // Four pieces in the cart already: the preview is for the quantity of the row after the add (GP-11).
    $carts->add($carts->getOrCreate(request()), $second, 4);

    $preview = quickPreview($first->sku." 2\n".$second->sku." 1\n".$third->sku.' 3');
    $prices = array_column(array_map(fn ($line): array => [$line->product?->id, $line->price], $preview->lines), 1, 0);

    expect($prices)->toBe([$first->id => 7000, $second->id => 4000, $third->id => 8000])
        ->and($preview->total())->toBe(2 * 7000 + 4000 + 3 * 8000);

    quickAdd(quickParsed($first->sku." 2\n".$second->sku." 1\n".$third->sku.' 3'));

    expect(cartUnitPrices())->toEqual($prices);
    expect($carts->summary($carts->current(request()))->itemsTotal)->toBe(2 * 7000 + 5 * 4000 + 3 * 8000);
})->with(ContractPriceMode::cases());

it('prices a queued file with the price list of the buyer (QO-08, CP-05)', function (): void {
    Queue::fake();
    ['customer' => $customer, 'products' => [$first, $second]] = contractBuyer();
    signInCustomer($this, $customer);
    $csv = "Артикул;Количество\n{$first->sku};2\n{$second->sku};5\n".implode("\n", array_map(fn (int $i): string => "NONE-{$i};1", range(1, 250)));

    $this->post('/quick-order/file', ['file' => UploadedFile::fake()->createWithContent('a.csv', $csv)])->assertRedirect('/quick-order');
    $upload = QuickOrderUpload::query()->firstOrFail();

    // The worker reads the file without a storefront request: the record holds no prices, they are decided on the page.
    do {
        (new ProcessQuickOrderFile($upload->id))->handle(app(QuickOrderUploads::class));
    } while ($upload->refresh()->status !== QuickOrderUploadStatus::Done);

    $component = Livewire::test(QuickOrder::class);
    expect($component->get('rows'))->toHaveCount(252);
    quickAdd($component);

    expect(cartUnitPrices())->toEqual([$first->id => 7000, $second->id => 4000])
        ->and(CartItem::query()->count())->toBe(2)
        ->and(app(ViewerContext::class)->group()->contractList)->not->toBeNull();

    $line = quickPreview($second->sku.' 1')->lines[0];
    expect($line->price)->toBe(4000)
        ->and(app(PriceResolver::class)->resolve($second, app(ViewerContext::class)->group(), 6)->source)->toBe(PriceSource::Contract);
});
