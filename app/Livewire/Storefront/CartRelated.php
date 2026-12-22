<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Enums\StorefrontSection;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductPresenter;
use App\Services\Catalog\RelatedProducts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «С этим покупают» of the cart page (RL-06). The parent gives it a key of the cart's composition: it is rendered
 * when the composition changes and stays untouched while quantities change.
 */
class CartRelated extends Component
{
    /** @var list<int> product ids of the cart positions in their order */
    #[Locked]
    public array $productIds = [];

    public function render(RelatedProducts $related, ProductPresenter $presenter, ViewerContext $viewer): View
    {
        $cards = $viewer->access()->allowsSection(StorefrontSection::Catalog)
            ? $presenter->many($related->forCart($this->productIds))
            : [];

        return view('livewire.storefront.cart-related', ['cards' => $cards]);
    }
}
