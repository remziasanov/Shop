<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Marketing\ConsentService;
use App\Support\PiiMask;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * SB-07: the refusal of advertising mail by the signed address of a letter. GET only shows a button (mail scanners
 * open links); POST refuses, also the one-click POST of a mail service (RFC 8058, no CSRF: the signature is the proof).
 * Never signs the visitor in. Works whatever the switches say.
 */
class UnsubscribeController extends Controller
{
    public function show(Request $request, string $uuid): Response
    {
        return $this->page($this->customer($request, $uuid), 'ask', $request->getRequestUri());
    }

    public function store(Request $request, string $uuid, ConsentService $consent): Response
    {
        $customer = $this->customer($request, $uuid);
        $message = $request->query('m');

        $consent->revoke(
            $customer,
            MarketingChannel::Email,
            $request->input('List-Unsubscribe') === 'One-Click' ? MarketingConsentSource::ListUnsubscribe : MarketingConsentSource::UnsubscribeLink,
            $request->ip(),
            $request->userAgent(),
            messageId: is_string($message) && ctype_digit($message) ? (int) $message : null,
        );

        return $this->page($customer, 'done', null);
    }

    /** A wrong signature and an unknown customer answer the same way. */
    private function customer(Request $request, string $uuid): Customer
    {
        abort_unless($request->hasValidSignature(), 404);

        return Customer::query()->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * @param  'ask'|'done'  $state
     */
    private function page(Customer $customer, string $state, ?string $action): Response
    {
        return response()->view('storefront.unsubscribe', [
            'state' => $state,
            'action' => $action,
            'email' => $customer->anonymized_at === null ? PiiMask::email($customer->email) : '',
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'no-store, private');
    }
}
