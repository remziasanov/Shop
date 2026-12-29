<?php

declare(strict_types=1);

namespace App\Services\Cart;

use App\Enums\QuickOrderLineStatus;
use App\Enums\StockDisplay;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Access\AccessSet;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Bundles\BundleAvailability;
use App\Services\Catalog\ProductPresenter;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Sales\AvailabilityService;
use App\Services\Variants\VariantLabel;
use App\Settings\B2bSettings;
use App\Settings\SalesSettings;
use App\Support\QtyLimit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * QO-02, QO-04, QO-05: what the typed rows mean for the current viewer: found, price, quantity and what needs
 * attention. Reads only, with a fixed number of queries whatever the number of rows (variants, products, variant labels,
 * two of prices, the cart; a bundle in the list adds the three of {@see BundleAvailability}).
 *
 * The cart itself decides again on every add ({@see CartService::add()}); nothing here reserves or writes.
 *
 * @phpstan-import-type Row from QuickOrderParser
 */
final class QuickOrderResolver
{
    public function __construct(
        private readonly ViewerContext $viewer,
        private readonly PriceResolver $prices,
        private readonly AvailabilityService $availability,
        private readonly ProductPresenter $presenter,
        private readonly BundleAvailability $bundles,
        private readonly VariantLabel $labels,
        private readonly AgeRestrictionResolver $age,
        private readonly CartService $carts,
        private readonly SalesSettings $sales,
        private readonly B2bSettings $settings,
    ) {}

    /**
     * @param  list<Row>  $rows
     */
    public function resolve(array $rows, Request $request): QuickOrderPreview
    {
        $access = $this->viewer->access();
        $showsPrices = $access->showsPrices();
        [$units, $variantsById] = $this->find($rows, $access);

        $this->bundles->hydrateAll(array_filter(array_values($units), fn (Product|ProductVariant $unit): bool => $unit instanceof Product));

        $variants = array_filter($units, fn (Product|ProductVariant $unit): bool => $unit instanceof ProductVariant);
        $labels = $this->labels->forManyJoined($variants);
        $book = $showsPrices && $units !== [] ? $this->prices->preload(array_values($units), $this->viewer->group()) : null;
        $inCart = [];
        $lineCount = 0;

        foreach ($this->carts->visitorItems($request)?->get(['cart_items.*']) ?? [] as $item) {
            $lineCount++;

            if ($item->bundle_choice === '') {
                $inCart[$item->product_id.':'.$item->variant_key] = (int) $item->qty;
            }
        }

        $lines = [];

        foreach ($rows as $index => $row) {
            $unit = $units[QuickOrderParser::key($row['sku'])] ?? null;

            if ($unit === null) {
                $lines[] = new QuickOrderLine($index, QuickOrderLineStatus::NotFound, $row['sku'], requested: $row['qty'], notes: [__('b2b.quick.notes.not_found')]);

                continue;
            }

            $lines[] = $this->line($index, $row, $unit, $labels, $book, $inCart, $lineCount, $access);
        }

        return new QuickOrderPreview($lines, $showsPrices);
    }

    /**
     * QO-04: products and variants by article with the rules of the catalog. A closed, hidden, switched off and unknown
     * article are all simply missing from the result.
     *
     * @param  list<Row>  $rows
     * @return array{array<string, Product|ProductVariant>, array<int, ProductVariant>} units by article key
     */
    private function find(array $rows, AccessSet $access): array
    {
        $skus = array_values(array_unique(array_filter(array_map(fn (array $row): string => trim($row['sku']), $rows), fn (string $sku): bool => $sku !== '')));

        if ($skus === [] || ! $access->allowsSection(StorefrontSection::Catalog)) {
            return [[], []];
        }

        $variants = $this->bySku(ProductVariant::query(), 'sku', $skus)->where('is_active', true)->get();
        $owners = $variants->pluck('product_id')->unique()->values()->all();

        $products = Product::query()
            ->visibleTo($access)
            ->where(function (Builder $query) use ($skus, $owners): void {
                $this->bySku($query, 'products.sku', $skus);

                if ($owners !== []) {
                    $query->orWhereIn('products.id', $owners);
                }
            })
            ->get()
            ->keyBy('id');

        $units = [];
        $byId = [];

        foreach ($products as $product) {
            $units[QuickOrderParser::key($product->sku)] = $product;
        }

        // A variant wins over a card with the same article.
        foreach ($variants as $variant) {
            $product = $products->get($variant->product_id);

            if ($product === null || ! $product->has_variants) {
                continue;
            }

            $variant->setRelation('product', $product);
            $units[QuickOrderParser::key($variant->sku)] = $variant;
            $byId[$variant->id] = $variant;
        }

        return [$units, $byId];
    }

    /**
     * Article match without regard to case: the MySQL collation of the column does that and uses the index; SQLite
     * (tests) compares lower-cased.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  list<string>  $skus
     * @return TQuery
     */
    private function bySku(Builder $query, string $column, array $skus): Builder
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $query->whereIn(DB::raw('lower('.$column.')'), array_map(mb_strtolower(...), $skus));
        }

        return $query->whereIn($column, $skus);
    }

    /**
     * @param  Row  $row
     * @param  array<int, string>  $labels
     * @param  array<string, int>  $inCart  quantity by «product:variant» of the rows of the cart
     */
    private function line(int $index, array $row, Product|ProductVariant $unit, array $labels, ?PriceBook $book, array $inCart, int &$lineCount, AccessSet $access): QuickOrderLine
    {
        $product = $unit instanceof ProductVariant ? $unit->stockProduct() : $unit;
        $variantId = $unit instanceof ProductVariant ? $unit->id : null;
        $url = route('product.show', array_filter(['slug' => $product->slug, 'variant' => $variantId]));
        $label = $variantId === null ? null : ($labels[$variantId] ?? '');
        $age = $this->age->forProduct($product)?->minAge();
        $common = [
            'sku' => $row['sku'], 'name' => $product->name, 'variantLabel' => $label === '' ? null : $label, 'url' => $url,
            'product' => $product, 'variantId' => $variantId, 'unit' => $product->unit, 'requested' => $row['qty'], 'age' => $age,
        ];

        // VR-12, BN-56: a card with variants or a bundle with a choice is bought on its page.
        if ($unit instanceof Product && ($unit->has_variants || ($unit->isBundle() && $unit->bundle_has_choice))) {
            return new QuickOrderLine($index, QuickOrderLineStatus::Attention, ...$common, notes: [__('b2b.quick.notes.choose_variant')]);
        }

        $actions = $this->availability->actionsFor($unit);
        $common['availability'] = $actions->backorder
            ? __('b2b.quick.notes.backorder')
            : ($this->presenter->availability($unit, $access)['text'] ?? null);
        $kind = $actions->cartKind($this->sales->reservation_via_cart);

        if ($kind === null) {
            return new QuickOrderLine($index, QuickOrderLineStatus::Attention, ...$common,
                notes: [__($actions->outOfStock ? 'b2b.quick.notes.out_of_stock' : 'b2b.quick.notes.not_for_cart')]);
        }

        $key = $product->id.':'.($variantId ?? 0);
        $before = $inCart[$key] ?? 0;
        $requested = $row['qty'] ?? 1;
        $qty = QtyLimit::clamp($requested);
        $status = QuickOrderLineStatus::Ready;
        $notes = [];
        $takeAll = false;
        $hideQty = false;
        $exact = $access->stockDisplay->resolve($this->sales->stock_display) === StockDisplay::Exact;

        if ($row['bad']) {
            $status = QuickOrderLineStatus::Attention;
            $notes[] = __('b2b.quick.notes.bad_qty');
        } elseif ($qty !== $requested) {
            $notes[] = __('b2b.quick.notes.changed', ['qty' => $qty]);
        }

        if ($before + $qty > QtyLimit::MAX) {
            $qty = max(0, QtyLimit::MAX - $before);

            if ($qty === 0) {
                $status = QuickOrderLineStatus::Attention;
                $notes[] = __('b2b.quick.notes.cart_max', ['qty' => QtyLimit::MAX]);
            } else {
                $notes[] = __('b2b.quick.notes.changed', ['qty' => $qty]);
            }
        }

        $limit = $actions->cartMaxQty($kind);

        if ($limit !== null && $qty > 0) {
            $free = max(0, $limit - $before);

            if ($free === 0) {
                $status = QuickOrderLineStatus::Attention;
                $notes[] = __('b2b.quick.notes.all_in_cart');
                $qty = 0;
            } elseif ($qty > $free) {
                if ($exact) {
                    $qty = $free;
                    $notes[] = __('b2b.quick.notes.available_only', ['qty' => $free]);
                } elseif ($row['all']) {
                    $qty = $free;
                    $hideQty = true;
                    $notes[] = __('b2b.quick.notes.take_all');
                } else {
                    // QO-04: no number while the storefront does not show the exact stock.
                    $status = QuickOrderLineStatus::Attention;
                    $notes[] = __('b2b.quick.notes.less_available');
                    $takeAll = true;
                }
            }
        }

        // QO-05: only so many rows in the cart after a quick order.
        if ($status === QuickOrderLineStatus::Ready && $before === 0) {
            if ($lineCount >= $this->settings->quick_order_cart_lines) {
                $status = QuickOrderLineStatus::Attention;
                $notes[] = __('b2b.quick.notes.cart_full', ['count' => $this->settings->quick_order_cart_lines]);
            } else {
                $lineCount++;
            }
        }

        if ($row['error'] !== null) {
            $status = QuickOrderLineStatus::Attention;
            $notes[] = $row['error'];
        }

        $price = null;

        if ($book !== null && ! $product->price_on_request) {
            // The tier of the quantity the cart row will have, so that the preview equals the cart (GP-11).
            $price = $this->prices->resolve($unit, $this->viewer->group(), max(1, $before + max(0, $qty)), $book)->unitPrice;
        }

        $ready = $status === QuickOrderLineStatus::Ready;

        return new QuickOrderLine($index, $status, ...$common, price: $price,
            qty: $ready ? $qty : $requested,
            sum: $price === null || ! $ready || $hideQty ? null : $price * $qty,
            notes: $notes, takeAll: $takeAll, editable: true, hideQty: $hideQty);
    }
}
