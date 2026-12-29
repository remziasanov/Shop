<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Cart\CartService;
use App\Services\Catalog\CategoryTree;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceResolver;
use App\Services\Sales\AvailabilityService;
use App\Services\Stock\Stockable;
use App\Services\Variants\VariantLabel;
use App\Settings\ReengagementSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * AC-05: the positions of a cart or an order that the customer's group can buy or reserve now, with the current price of
 * the group. Restricted (16+/18+) products are left out until «Показывать товары 18+» is on.
 *
 * @phpstan-type Position array{product: Product, variant: ProductVariant|null, label: string|null, qty: int, price: int|null, total: int}
 */
final class AvailablePositions
{
    public function __construct(
        private readonly ViewerContext $viewer,
        private readonly AvailabilityService $availability,
        private readonly CategoryTree $tree,
        private readonly AgeRestrictionResolver $ages,
    ) {}

    /**
     * @return list<Position>
     */
    public function ofCart(Cart $cart, Customer $customer): array
    {
        return $this->asCustomer($customer, function () use ($cart): array {
            $positions = [];

            foreach (app(CartService::class)->summary($cart)->lines as $line) {
                if ($line->unavailable || $line->kind === null || $line->product === null) {
                    continue;
                }

                $unit = $line->variant !== null ? $line->variant->setRelation('product', $line->product) : $line->product;
                $actions = $this->availability->actionsFor($unit);

                if (! $this->allowed($line->product) || $this->soldOut($unit)) {
                    continue;
                }

                $positions[] = [
                    'product' => $line->product,
                    'variant' => $line->variant,
                    // BN-64: two lines of one bundle differ by the chosen variants only.
                    'label' => $line->item->bundle_choice !== '' && $line->bundle !== null ? $line->bundle->text() : $line->variantLabel,
                    'qty' => $line->qty,
                    'price' => $actions->showPrice ? $line->currentPrice : null,
                    'total' => $line->lineTotal,
                ];
            }

            return $positions;
        });
    }

    /**
     * @return list<Position>
     */
    public function ofOrder(Order $order, Customer $customer): array
    {
        return $this->asCustomer($customer, function () use ($order): array {
            $items = $order->items()->with(['product', 'variant'])->get();
            $resolver = app(PriceResolver::class);
            $settings = app(SalesSettings::class);
            $labels = app(VariantLabel::class)->forMany($items->pluck('variant')->filter());
            $group = $this->viewer->group();
            $wanted = [];

            foreach ($items as $item) {
                $product = $item->product;
                $variant = $item->variant_id !== null ? $item->variant : null;

                if ($product === null || ! $product->is_active || ! $this->tree->isVisible($product->category_id)
                    || ! $this->viewer->access()->canSeeProduct($product) || ! $this->allowed($product)
                    || ($product->has_variants !== ($item->variant_id !== null))
                    || ($item->variant_id !== null && ($variant === null || $variant->trashed() || ! $variant->is_active))) {
                    continue;
                }

                $unit = $variant !== null ? $variant->setRelation('product', $product) : $product;
                $actions = $this->availability->actionsFor($unit);

                if ($actions->cartKind($settings->reservation_via_cart) === null || $this->soldOut($unit)) {
                    continue;
                }

                $wanted[] = ['item' => $item, 'product' => $product, 'variant' => $variant, 'unit' => $unit, 'showPrice' => $actions->showPrice];
            }

            // The prices of all positions in one load (NF-118).
            $book = $resolver->preload(array_column($wanted, 'unit'), $group);
            $positions = [];

            foreach ($wanted as ['item' => $item, 'product' => $product, 'variant' => $variant, 'unit' => $unit, 'showPrice' => $showPrice]) {
                $price = $resolver->resolve($unit, $group, $item->qty, $book)->unitPrice;
                $positions[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'label' => $variant !== null ? ($labels[$variant->id] ?? null) : null,
                    'qty' => $item->qty,
                    'price' => $showPrice ? $price : null,
                    'total' => $price * $item->qty,
                ];
            }

            return $positions;
        });
    }

    /**
     * The product block of a mailing (ML-15): the chosen products this customer may see, with the price of their group.
     *
     * @param  list<int>  $productIds
     * @return list<array{product: Product, price: string}> in the chosen order
     */
    public function ofProducts(array $productIds, Customer $customer): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->asCustomer($customer, function () use ($productIds): array {
            $products = Product::query()->whereKey($productIds)->with(['variants', 'mainImage'])->get()->keyBy('id');
            $resolver = app(PriceResolver::class);
            $group = $this->viewer->group();
            $wanted = [];

            foreach ($productIds as $id) {
                $product = $products->get($id);

                if ($product === null || ! $product->is_active || ! $this->tree->isVisible($product->category_id)
                    || ! $this->viewer->access()->canSeeProduct($product) || ! $this->allowed($product)) {
                    continue;
                }

                $variant = $product->has_variants ? $product->variants->firstWhere('is_active', true) : null;

                if ($product->has_variants && $variant === null) {
                    continue;
                }

                $unit = $variant !== null ? $variant->setRelation('product', $product) : $product;
                $wanted[] = ['product' => $product, 'unit' => $unit, 'showPrice' => $this->availability->actionsFor($unit)->showPrice];
            }

            // The prices of all products in one load (NF-118).
            $book = $resolver->preload(array_column($wanted, 'unit'), $group);
            $rows = [];

            foreach ($wanted as ['product' => $product, 'unit' => $unit, 'showPrice' => $showPrice]) {
                $rows[] = ['product' => $product, 'price' => $showPrice
                    ? Money::format($resolver->resolve($unit, $group, 1, $book)->unitPrice)
                    : __('notifications.mail.price_on_request')];
            }

            return $rows;
        });
    }

    /**
     * The rows of the product block: at most five, all leading to `$url`.
     *
     * @param  list<Position>  $positions
     * @return array{products: list<array{name: string, url: string, image: string|null, price: string}>, more: int}
     */
    public function rows(array $positions, string $url): array
    {
        $shown = array_slice($positions, 0, 5);
        $rows = [];
        // One query for the pictures of all rows (NF-118).
        (new Collection(array_column($shown, 'product')))->loadMissing('mainImage');

        foreach ($shown as $position) {
            $image = $position['product']->mainImage;
            $name = $position['product']->name.($position['label'] !== null ? ' ('.$position['label'].')' : '');

            $rows[] = [
                'name' => $name.' × '.$position['qty'],
                'url' => $url,
                'image' => $image === null ? null : url($image->urlSmall()),
                'price' => $position['price'] === null ? __('notifications.mail.price_on_request') : Money::format($position['price']),
            ];
        }

        return ['products' => $rows, 'more' => count($positions) - count($shown)];
    }

    /** A tracked unit with nothing free is left out, even when it may be ordered ahead. */
    private function soldOut(Stockable $unit): bool
    {
        if (! app(SalesSettings::class)->stock_tracking) {
            return false;
        }

        $available = $unit->availableQty();

        return $available !== null && $available <= 0;
    }

    private function allowed(Product $product): bool
    {
        return app(ReengagementSettings::class)->adult_in_messages || $this->ages->forProduct($product) === null;
    }

    /**
     * Prices and visibility of the customer's group (queue code has no session).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asCustomer(Customer $customer, callable $callback): mixed
    {
        $group = CustomerGroup::query()->withPriceData()->find($customer->customer_group_id);
        // CP-05: the letter shows the prices the recipient pays.
        $this->viewer->actingAs(app(ContractPrices::class)->apply($group !== null && $group->is_active ? $group : CustomerGroup::retail(), $customer));

        try {
            return $callback();
        } finally {
            $this->viewer->actingAs(null);
        }
    }
}
