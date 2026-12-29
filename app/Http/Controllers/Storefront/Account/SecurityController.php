<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\VerificationPurpose;
use App\Exceptions\CustomerAuthException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Http\Requests\Account\CodeRequest;
use App\Models\CustomerCompany;
use App\Services\Customers\AccountDeletionService;
use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\Customers\CustomerAuthService;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;
use App\Settings\B2bSettings;
use App\Settings\CustomerSettings;
use App\Support\PiiMask;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Безопасность» (CA-16): deleting the account, confirmed by a code from the mail. The deletion is a request: the
 * account is closed for sign-in, every session ends, and the data are anonymized after the cancel period.
 */
class SecurityController extends Controller
{
    use RendersAccountPages;

    public function show(Request $request, CustomerSettings $settings, LoyaltyFeatures $points, LoyaltyPayments $loyalty): View
    {
        // LP-32: what the deletion burns; nothing is read while points are off.
        $account = $points->enabled() ? $loyalty->view($this->currentCustomer($request)->id) : null;

        return $this->page('security', __('account.security.title'), [
            'burningPoints' => $account === null ? 0 : $account['balance'] + $account['pending'],
            'graceDays' => $settings->deletion_grace_days,
        ]);
    }

    /**
     * Step 1: a code goes to the address of the customer.
     */
    public function requestDeletion(Request $request, AccountDeletionService $deletion): RedirectResponse
    {
        try {
            $deletion->requestCode($this->currentCustomer($request), (string) $request->ip(), RegisterController::bindingToken($request));
        } catch (CustomerAuthException $e) {
            return $this->failure($request, $e);
        }

        return redirect()->route('customer.security.delete')->with('status', __('account.security.code_sent'));
    }

    public function showConfirm(Request $request, CustomerSettings $settings): View
    {
        $customer = $this->currentCustomer($request);

        return $this->page('delete-confirm', __('account.security.confirm_title'), [
            // CO-10: companies the deletion would close; the customer confirms that or hands them over first.
            'closingCompanies' => $this->closing($customer->id),
            'maskedEmail' => PiiMask::email($customer->email),
            'graceDays' => $settings->deletion_grace_days,
            'resendSeconds' => $this->resendSeconds($customer->email, VerificationPurpose::DeleteAccount),
        ]);
    }

    /**
     * «Отправить код ещё раз» for the deletion code; the service enforces the pause.
     */
    public function resendDeletionCode(Request $request, AccountDeletionService $deletion): RedirectResponse
    {
        try {
            $deletion->requestCode($this->currentCustomer($request), (string) $request->ip(), RegisterController::bindingToken($request));
        } catch (CustomerAuthException $e) {
            return $this->failure($request, $e);
        }

        return back()->with('status', __('account.resend.done'));
    }

    /**
     * Step 2: the right code requests the deletion and signs the customer out everywhere.
     */
    public function confirmDeletion(CodeRequest $request, AccountDeletionService $deletion, CustomerAuthService $auth): RedirectResponse
    {
        if ($this->closing($this->currentCustomer($request)->id) !== [] && ! $request->boolean('close_companies')) {
            return back()->withErrors(['close_companies' => __('b2b.companies.errors.confirm_closing')]);
        }

        try {
            $deletion->confirm($this->currentCustomer($request), $request->code(), (string) $request->ip(), RegisterController::bindingToken($request));
        } catch (CustomerAuthException $e) {
            return $this->failure($request, $e);
        }

        $auth->signOut($request);

        return redirect()->route('customer.login')->with('status', __('account.security.requested'));
    }

    /**
     * @return list<CustomerCompany>
     */
    private function closing(int $customerId): array
    {
        // CO-10: also after the function was switched off, as the anonymization closes or deletes the company anyway.
        return app(B2bSettings::class)->companies_seen ? app(CompanyAccountErasure::class)->closing($customerId) : [];
    }
}
