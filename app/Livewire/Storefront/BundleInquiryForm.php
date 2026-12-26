<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Livewire\Storefront\Concerns\SelectsBundleChoice;
use App\Services\Sales\AvailabilityService;
use Illuminate\Contracts\View\View;

/**
 * «Отправить заявку» about a bundle with choosable rows (BN-62, BN-65).
 */
class BundleInquiryForm extends InquiryForm
{
    use SelectsBundleChoice;

    public function render(AvailabilityService $availability): View
    {
        return parent::render($availability)->with('bundleChoice', true);
    }
}
