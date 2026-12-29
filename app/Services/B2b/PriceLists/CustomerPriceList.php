<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Pricing\ContractPrices;
use App\Services\Variants\VariantLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * CP-09: «Ваши цены по договору» of the cabinet: the working list of the buyer and its rows, only for the units the
 * buyer's group may see (CP-06). The name and the code of the list are never shown.
 */
final class CustomerPriceList
{
    public function __construct(
        private readonly ContractPrices $contracts,
        private readonly ViewerContext $viewer,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * The working list of the buyer, null when there is none or their group sees no prices (GP-20). A buyer without an
     * assigned list costs no query (NF-176).
     */
    public function current(Customer $customer): ?PriceList
    {
        $id = $this->contracts->priceListIdFor($customer);

        if ($id === null || ! $this->contracts->enabled() || ! $this->viewer->access()->showsPrices()) {
            return null;
        }

        return $this->contracts->liveList($id);
    }

    /**
     * @return Builder<PriceListItem>
     */
    public function rows(PriceList $list): Builder
    {
        return PriceListItem::query()
            ->where('price_list_id', $list->id)
            ->whereIn('product_id', Product::query()->storefront()->select('products.id'))
            ->where(fn (Builder $query) => $query->whereNull('variant_id')
                ->orWhereHas('variant', fn (Builder $variant) => $variant->where('is_active', true)));
    }

    /**
     * Name of a row's unit with the variant label.
     */
    public function unitName(PriceListItem $item): string
    {
        $name = (string) ($item->product->name ?? '');

        if ($item->variant === null) {
            return $name;
        }

        $item->variant->setRelation('product', $item->product);

        return $name.' ('.$this->labels->for($item->variant).')';
    }
}
