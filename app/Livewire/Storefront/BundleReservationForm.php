<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Livewire\Storefront\Concerns\SelectsBundleChoice;
use App\Services\Sales\AvailabilityService;
use App\Settings\SalesSettings;
use Illuminate\Contracts\View\View;

/**
 * «Зарезервировать» of a bundle with choosable rows (BN-62, BN-65).
 */
class BundleReservationForm extends ReservationForm
{
    use SelectsBundleChoice;

    public function render(AvailabilityService $availability, SalesSettings $settings): View
    {
        return parent::render($availability, $settings)->with('bundleChoice', true);
    }
}
