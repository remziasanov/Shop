<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\CompanyMemberStatus;
use App\Exceptions\CompanyException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\Customer;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Settings\CustomerSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * CO-07: the link of an invitation. A guest signs in or registers first and comes back to the same page; only the owner
 * of the confirmed address can accept. No account is made for anybody.
 */
class CompanyInvitationController extends Controller
{
    use RendersAccountPages;

    public function show(Request $request, string $token, CompanyInvitationService $invitations, CustomerSettings $settings): View
    {
        $member = $invitations->find($token);
        $customer = $request->user('customer');

        if ($member !== null && ! $customer instanceof Customer) {
            // Back here after signing in or registering.
            $request->session()->put('url.intended', route('customer.company.invitation', $token));
        }

        return $this->page('company-invitation', __('b2b.companies.invitation.title'), [
            'token' => $token,
            'member' => $member,
            'signedIn' => $customer instanceof Customer,
            'registrationEnabled' => $settings->registration_enabled,
        ]);
    }

    public function accept(Request $request, string $token, CompanyInvitationService $invitations): RedirectResponse
    {
        $customer = $request->user('customer');

        if (! $customer instanceof Customer) {
            return redirect()->route('customer.company.invitation', $token);
        }

        try {
            $status = $invitations->accept($customer, $token);
        } catch (CompanyException $e) {
            return redirect()->route('customer.company.invitation', $token)->withErrors(['invitation' => $e->getMessage()]);
        }

        return redirect()->route('customer.company')->with('status', __($status === CompanyMemberStatus::Active
            ? 'b2b.companies.invitation.accepted' : 'b2b.companies.invitation.pending'));
    }
}
