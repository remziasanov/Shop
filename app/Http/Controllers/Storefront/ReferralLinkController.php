<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Loyalty\ReferralLinks;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * LP-37: `/r/{code}`: always a 302 to the home page with noindex, with or without a mark, so nothing tells whether a
 * code exists. 60 requests a minute per client; a counter that cannot be locked refuses (fail closed).
 */
class ReferralLinkController extends Controller
{
    private const PER_MINUTE = 60;

    public function __invoke(Request $request, string $code, ReferralLinks $links): RedirectResponse
    {
        abort_if(AtomicRateLimiter::hit('referral-link:'.ClientIpKey::of($request->ip()), 60) > self::PER_MINUTE, 429);

        $links->accept($request, $code);

        return redirect()->route('home', [], 302)->withHeaders(['X-Robots-Tag' => 'noindex']);
    }
}
