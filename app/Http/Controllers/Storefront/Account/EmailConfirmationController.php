<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\VerificationPurpose;
use App\Exceptions\CustomerAuthException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Http\Requests\Account\CodeRequest;
use App\Services\Customers\CustomerAuthService;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Loyalty\ReferralBinding;
use App\Services\PhoneVerification\PhoneVerificationGate;
use App\Services\Telegram\MiniApp\TelegramSessionService;
use App\Support\PiiMask;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Confirmation of the e-mail address by the registration code (CA-03, CA-04): the account is usable after it, and the
 * customer is signed in.
 */
class EmailConfirmationController extends Controller
{
    use RendersAccountPages;

    public function show(Request $request): View|RedirectResponse
    {
        $email = $this->pendingEmail($request);

        if ($email === null) {
            return redirect()->route('customer.register');
        }

        return $this->page('confirm', __('account.confirm.title'), [
            'maskedEmail' => PiiMask::email($email),
            'resendSeconds' => $this->resendSeconds($email, VerificationPurpose::Register),
        ]);
    }

    public function store(CodeRequest $request, CustomerAuthService $auth, PhoneVerificationGate $gate): RedirectResponse
    {
        $email = $this->pendingEmail($request);

        if ($email === null) {
            return redirect()->route('customer.register');
        }

        try {
            // LP-39: the mark of the visitor belongs to the new account.
            $referrals = app(ReferralBinding::class);
            $referrerId = $referrals->mark($request);
            $customer = $auth->confirmRegistration($email, $request->code(), (string) $request->ip(), RegisterController::bindingToken($request), $referrerId);

            if ($referrerId !== null) {
                app(ReferralAttribution::class)->forget($request);
            }
        } catch (CustomerAuthException $e) {
            return $this->failure($request, $e);
        }

        $request->session()->forget([RegisterController::PENDING_EMAIL_KEY, RegisterController::BINDING_KEY]);
        $auth->signIn($customer, $request);
        // TM-04 (в): the confirmed registration links this Telegram to the new account.
        app(TelegramSessionService::class)->linkSessionAccount($request->session(), $customer);

        // PV-13 б: the call to the phone starts only after the e-mail is confirmed; the customer decides on the next page.
        return redirect()->intended($gate->accountPrompt($customer) ? route('customer.phone') : route('account'))->with('status', __('account.confirm.done'));
    }

    public function resend(Request $request, CustomerAuthService $auth): RedirectResponse
    {
        $email = $this->pendingEmail($request);

        if ($email === null) {
            return redirect()->route('customer.register');
        }

        try {
            $auth->resendRegistrationCode($email, (string) $request->ip(), RegisterController::bindingToken($request));
        } catch (CustomerAuthException $e) {
            return $this->failure($request, $e);
        }

        return back()->with('status', __('account.confirm.resent'));
    }

    private function pendingEmail(Request $request): ?string
    {
        $email = $request->session()->get(RegisterController::PENDING_EMAIL_KEY);

        return is_string($email) && $email !== '' ? $email : null;
    }
}
