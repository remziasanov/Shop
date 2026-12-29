<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\Customer;
use App\Services\Access\ViewerContext;
use App\Services\B2b\Credit\CreditService;
use App\Services\B2b\PriceLists\CustomerPriceList;
use App\Services\Certificates\CertificateCabinet;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Loyalty\LoyaltyCabinet;
use App\Services\Loyalty\ReferralCabinet;
use App\Services\PhoneVerification\PhoneVerificationGate;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The landing page of the cabinet (CA-19). The sections (orders, addresses, company, notifications) are added to the
 * `account.sections` list of the view by the cabinet stages.
 */
class AccountController extends Controller
{
    use RendersAccountPages;

    public function index(Request $request, ViewerContext $viewer, CustomerNotificationService $notifications, PhoneVerificationGate $gate, CertificateCabinet $certificates, LoyaltyCabinet $loyalty, ReferralCabinet $referrals, CustomerPriceList $contractList, CompanyAccess $companies, CreditService $credit): View
    {
        $customer = $request->user('customer');
        abort_unless($customer instanceof Customer, 403);

        return $this->page('index', __('account.index.title'), [
            'customer' => $customer,
            'groupName' => $viewer->group()->name,
            'unreadCount' => $notifications->unreadCount($customer),
            'phonePrompt' => $gate->accountPrompt($customer),
            'phoneLocked' => $gate->accountBlocked($customer),
            'hasCertificates' => $certificates->has($customer),
            'points' => $loyalty->summary($customer, $viewer->group()),
            'referral' => $referrals->visible($customer, $viewer->group()),
            'contractList' => $contractList->current($customer),
            'companiesOn' => $companies->participates($customer),
            // CR-07: only for a buyer with terms; nothing is read while deferred payment is off.
            'hasCredit' => $credit->enabled() && $credit->accountForCabinet($customer) !== null,
        ]);
    }
}
