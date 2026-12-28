<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Livewire\Storefront\Concerns\SelectsBundleChoice;
use App\Models\Product;
use App\Services\Sales\AvailabilityService;
use App\Settings\SalesSettings;
use Illuminate\Contracts\View\View;

/**
 * «В корзину» of a bundle with choosable rows (BN-62).
 */
class BundleAddToCart extends AddToCart
{
    use SelectsBundleChoice {
        variantError as choiceError;
    }

    protected function variantError(Product $product): string
    {
        $missing = $this->missingChoice($product);

        if ($missing !== null) {
            $this->dispatch('bundle-choice-focus', id: $missing);
        }

        return $this->choiceError($product);
    }

    public function render(AvailabilityService $availability, SalesSettings $settings): View
    {
        return parent::render($availability, $settings)->with('bundleChoice', true);
    }
}
