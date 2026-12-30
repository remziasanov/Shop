<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\MetrikaPriceMode;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\CategoryTree;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Seo\JsonLd;
use App\Services\Variants\VariantLabel;
use App\Services\Variants\VariantPickerData;
use App\Settings\MarketingSettings;
use App\Support\Money;

/**
 * AN-04…AN-07: the objects of Metrika e-commerce, built on the server. Money comes from kopecks as a decimal string;
 * no personal data is ever part of them.
 */
final class EcommercePayload
{
    public const CURRENCY = 'RUB';

    /** Session flash of the plain «В корзину» form: the encoded `add` block of the next page. */
    public const FLASH_ADD = 'cart_ecommerce_add';

    public function __construct(private readonly CategoryTree $categories, private readonly MarketingSettings $settings) {}

    /**
     * The unit price an event carries: what the viewer sees, or the retail one (the setting); a hidden price stays hidden.
     */
    public function eventPrice(?int $viewerKopecks, Product|ProductVariant $unit): ?int
    {
        return $viewerKopecks === null || ! $this->retailPrices() ? $viewerKopecks : $unit->retailPriceKopecks();
    }

    private function retailPrices(): bool
    {
        return $this->settings->metrika_price_mode === MetrikaPriceMode::Retail;
    }

    /**
     * The offer id of the feed (D-227): `{product_id}` or `{product_id}v{variant_id}`.
     */
    public static function offerId(int $productId, ?int $variantId = null): string
    {
        return $variantId === null ? (string) $productId : $productId.'v'.$variantId;
    }

    /**
     * @param  int|null  $unitKopecks  the price of the viewer's group; null leaves `price` out (hidden or «по запросу»)
     * @return array<string, string|int>
     */
    public function product(Product $product, ?int $variantId, ?string $variantLabel, ?int $unitKopecks, ?int $quantity = null): array
    {
        $path = array_map(fn ($node): string => $node->name, $this->categories->breadcrumbs($product->category_id));

        return array_filter([
            'id' => self::offerId($product->id, $variantId),
            'name' => $product->name,
            'brand' => $product->brand,
            'category' => implode('/', array_slice($path, 0, 5)),
            'variant' => $variantLabel,
            'price' => $unitKopecks === null ? null : Money::toRubles($unitKopecks),
            'quantity' => $quantity,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * AN-06: a unit added to or removed from the cart, priced for the viewer's group at the row's quantity. Unlike
     * {@see product()} on a page view, this reads the variant label and the price (a cart action, not a page).
     *
     * @param  PriceBook|null  $book  prices loaded once for a list of units
     * @param  string|null  $label  the variant label when it is known already
     * @return array<string, string|int>
     */
    public function cartUnit(Product $product, ?ProductVariant $variant, int $rowQty, int $quantity, ?PriceBook $book = null, ?string $label = null): array
    {
        $price = null;

        if (! $product->price_on_request && app(ViewerContext::class)->access()->showsPrices()) {
            $variant?->setRelation('product', $product);
            $price = $this->retailPrices()
                ? ($variant ?? $product)->retailPriceKopecks()
                : app(PriceResolver::class)->resolve($variant ?? $product, app(ViewerContext::class)->group(), max(1, $rowQty), $book)->unitPrice;
        }

        $label ??= $variant === null ? null : app(VariantLabel::class)->for($variant);

        return $this->product($product, $variant?->id, $label, $price, $quantity);
    }

    /**
     * AN-06: the data layer object of the `add` event printed into a page (the Livewire components send the unit itself).
     *
     * @param  array<string, string|int>  $product
     * @return array<string, mixed>
     */
    public function add(array $product): array
    {
        return $this->addMany([$product]);
    }

    /**
     * BT-10: the rows of «Добавить оба» in one payload.
     *
     * @param  list<array<string, string|int|float>>  $products
     * @return array<string, mixed>
     */
    public function addMany(array $products): array
    {
        return ['currencyCode' => self::CURRENCY, 'add' => ['products' => $products]];
    }

    /**
     * AN-05: the label of the preselected variant from the data of the picker, without queries.
     */
    public static function pickerLabel(VariantPickerData $picker): ?string
    {
        $values = (array) ($picker->variant($picker->selectedId)['v'] ?? []);
        $parts = [];

        foreach ($picker->axes as $i => $axis) {
            foreach ($axis['values'] as $value) {
                if ($value['id'] === ($values[$i] ?? null)) {
                    $parts[] = __('variants.label.pair', ['option' => $axis['name'], 'value' => $value['text']]);
                }
            }
        }

        return $parts === [] ? null : implode(__('variants.label.separator'), $parts);
    }

    /**
     * @param  array<string, string|int>  $product
     * @return array<string, mixed>
     */
    public function detail(array $product): array
    {
        return ['currencyCode' => self::CURRENCY, 'detail' => ['products' => [$product]]];
    }

    /**
     * AN-07: from the snapshot of the request only (no product queries).
     *
     * @return array<string, mixed>
     */
    public function purchase(Order $order): array
    {
        // Retail prices: no `revenue` either (the total of a one-line order is the contract price), the counter adds up
        // the prices it got.
        $retail = $this->retailPrices();
        $action = array_filter([
            'id' => $order->number,
            'revenue' => $retail || $order->total === null ? null : Money::toRubles(Money::fromRubles($order->total)),
            'coupon' => $order->promo_code,
        ], fn (?string $value): bool => $value !== null && $value !== '');

        $products = $order->items->map(fn (OrderItem $item): array => array_filter([
            'id' => $item->product_id === null ? $item->sku : self::offerId($item->product_id, $item->variant_id),
            'name' => $item->name,
            'variant' => $item->variant_label,
            'price' => match (true) {
                $item->price === null => null,
                ! $retail => Money::toRubles(self::soldPrice($item)),
                default => $item->retail_price === null ? null : Money::toRubles(Money::fromRubles($item->retail_price)),
            },
            'quantity' => $item->qty,
        ], fn (mixed $value): bool => $value !== null && $value !== ''))->values()->all();

        return ['currencyCode' => self::CURRENCY, 'purchase' => ['actionField' => $action, 'products' => $products]];
    }

    /** DS-17: the unit price of a line with an automatic discount is the price after it and after the promo code. */
    private static function soldPrice(OrderItem $item): int
    {
        $price = Money::fromRubles($item->price);
        $auto = Money::fromRubles((string) $item->auto_discount);

        $points = Money::fromRubles($item->points_discount ?? '0');

        if ($auto + $points <= 0 || $item->qty < 1) {
            return $price;
        }

        return intdiv(max(0, Money::fromRubles((string) $item->total) - $auto - Money::fromRubles((string) $item->promo_discount) - $points), $item->qty);
    }

    /**
     * JSON for a `<script type="application/json">` block: escaped like JSON-LD, with `price` and `revenue` as numbers
     * made of their decimal strings (no floats). A quote inside a name is written as \u0022, so a name cannot forge the pattern.
     *
     * @param  array<string, mixed>  $data
     */
    public static function encode(array $data): string
    {
        return (string) preg_replace('/"(price|revenue)":"(-?\d+\.\d{2})"/', '"$1":$2', JsonLd::encode($data));
    }
}
