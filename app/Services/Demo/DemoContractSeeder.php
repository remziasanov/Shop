<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Support\Money;
use Illuminate\Support\Str;
use Throwable;

/**
 * NF-182: something to look at once contract prices are switched on: the price list «Демо: договор» on ten demo products,
 * assigned to a demo wholesale customer. No switch is turned on. The list is recognised by its code and the customer by
 * the demo address, so `--fresh` removes only them.
 */
final class DemoContractSeeder
{
    public const CODE = 'demo-contract';

    public const NAME = 'Демо: договор';

    public const EMAIL = 'demo-wholesale@example.test';

    private const PRODUCTS = 10;

    public function run(): void
    {
        $list = PriceList::query()->firstOrCreate(['code' => self::CODE], ['name' => self::NAME, 'note' => __('b2b.price_lists.demo_note')]);
        $products = Product::query()
            ->where('sku', 'like', DemoCatalogSeeder::SKU_PREFIX.'%')
            ->where('has_variants', false)->where('price_on_request', false)->whereNull('bundle_parts_price')
            ->where('base_price', '>', 0)
            ->orderBy('sku')->limit(self::PRODUCTS)->get();

        foreach ($products as $product) {
            // 85 % of the base price, in kopecks.
            $price = max(1, intdiv(Money::fromRubles((string) $product->base_price) * 85, 100));
            PriceListItem::query()->firstOrCreate(
                // `variant_key` is derived from `variant_id` by the model when the row is saved.
                ['price_list_id' => $list->id, 'product_id' => $product->id, 'variant_id' => null, 'min_qty' => 1],
                ['price' => Money::toRubles($price)],
            );
        }

        $customer = Customer::query()->where('email', self::EMAIL)->first();

        if ($customer === null) {
            $customer = new Customer;
            $customer->forceFill([
                'name' => __('b2b.price_lists.demo_customer'),
                'email' => self::EMAIL,
                'password' => Str::random(40),
                'email_verified_at' => now(),
                'consent_at' => now(),
                'customer_group_id' => (CustomerGroup::query()->where('code', 'opt')->first() ?? CustomerGroup::retail())->id,
            ]);
        }

        $customer->forceFill(['price_list_id' => $list->id])->save();
    }

    public function fresh(): void
    {
        $customer = Customer::query()->where('email', self::EMAIL)->first();

        if ($customer !== null) {
            try {
                $customer->delete();
            } catch (Throwable) {
                // Requests of the demo customer stay with them.
            }
        }

        PriceList::query()->where('code', self::CODE)->delete();
    }
}
