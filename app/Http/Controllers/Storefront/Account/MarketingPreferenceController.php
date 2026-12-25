<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\MarketingFeatures;
use App\Support\AtomicRateLimiter;
use App\Support\TelegramMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Новости и предложения» of the cabinet (SB-06): one channel on or off, at once, at most 10 requests a minute.
 */
class MarketingPreferenceController extends Controller
{
    use RendersAccountPages;

    public const PER_MINUTE = 10;

    public function __invoke(Request $request, ConsentService $consent, MarketingFeatures $features): RedirectResponse
    {
        abort_unless($features->consent(), 404);
        $customer = $this->currentCustomer($request);
        abort_if(AtomicRateLimiter::hit('marketing-preference:'.$customer->id, 60) > self::PER_MINUTE, 429);

        $data = $request->validate([
            'channel' => ['required', Rule::enum(MarketingChannel::class)],
            'enabled' => ['required', 'boolean'],
        ]);
        $channel = MarketingChannel::from($data['channel']);
        $source = TelegramMode::active() ? MarketingConsentSource::MiniApp : MarketingConsentSource::Account;

        if ($request->boolean('enabled')) {
            $consent->grant($customer, $source, [$channel], $request->ip(), $request->userAgent());
        } else {
            $consent->revoke($customer, $channel, $source, $request->ip(), $request->userAgent());
        }

        return redirect()->route('customer.notifications')->with('status', __('consent.cabinet.saved'));
    }
}
