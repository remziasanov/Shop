<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Settings\LoyaltySettings;
use App\Support\StorefrontCookie;
use App\Support\TelegramMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * LP-38, D-354: who invited this visitor. The first link wins: a living mark is never overwritten. The mark is the
 * encrypted cookie `shop_ref` (and, in the Telegram mode, the session) holding the referrer's id and the time only.
 */
final class ReferralAttribution
{
    public const COOKIE = 'shop_ref';

    public function __construct(private readonly LoyaltySettings $settings) {}

    public function remember(Request $request, int $referrerId): void
    {
        if ($this->current($request) !== null) {
            return;
        }

        $value = $referrerId.'.'.now()->getTimestamp();
        Cookie::queue(StorefrontCookie::make(self::COOKIE, $value, $this->settings->referral_cookie_days * 1440, true, null, $request));

        if ($request->hasSession() && TelegramMode::active($request->session())) {
            $request->session()->put(self::COOKIE, $value);
        }
    }

    /** The id of the referrer of a living mark. */
    public function current(Request $request): ?int
    {
        $values = [$request->cookie(self::COOKIE)];

        if ($request->hasSession() && TelegramMode::active($request->session())) {
            $values[] = $request->session()->get(self::COOKIE);
        }

        foreach ($values as $value) {
            if (is_string($value) && preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,12})$/', $value, $m) === 1
                && (int) $m[2] >= now()->subDays($this->settings->referral_cookie_days)->getTimestamp()) {
                return (int) $m[1];
            }
        }

        return null;
    }

    public function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::COOKIE);
        }

        if ($request->cookies->has(self::COOKIE)) {
            $request->cookies->remove(self::COOKIE);
            Cookie::queue(StorefrontCookie::build(self::COOKIE, '', 1, true, null, $request));
        }
    }
}
