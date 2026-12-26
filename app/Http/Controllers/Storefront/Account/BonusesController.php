<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Services\Access\ViewerContext;
use App\Services\Loyalty\LoyaltyCabinet;
use App\Services\Loyalty\LoyaltyNoticeSettings;
use App\Services\Loyalty\ReferralCabinet;
use App\Settings\LoyaltySettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * LP-28: «Баллы» of the cabinet, also in the Mini App; 404 while points are off.
 */
class BonusesController extends Controller
{
    use RendersAccountPages;

    public function show(Request $request, ViewerContext $viewer, LoyaltyCabinet $cabinet, LoyaltySettings $settings, ReferralCabinet $referrals): View
    {
        $customer = $this->currentCustomer($request);
        $summary = $cabinet->summary($customer, $viewer->group());
        abort_if($summary === null, 404);

        return $this->page('bonuses', __('loyalty.cabinet.title'), [
            'summary' => $summary,
            'dates' => $cabinet->dates($customer),
            'history' => $cabinet->history($customer),
            'settings' => $settings,
            'notices' => $customer->loyalty_notices,
            'referral' => $referrals->view($customer, $viewer->group()),
        ]);
    }

    /** LP-26: «Уведомления о баллах». */
    public function notices(Request $request, ViewerContext $viewer, LoyaltyCabinet $cabinet, LoyaltyNoticeSettings $notices): RedirectResponse
    {
        $customer = $this->currentCustomer($request);
        abort_if($cabinet->summary($customer, $viewer->group()) === null, 404);
        $notices->set($customer, $request->boolean('loyalty_notices'));

        return redirect()->route('customer.bonuses')->with('status', __('loyalty.cabinet.saved'));
    }
}
