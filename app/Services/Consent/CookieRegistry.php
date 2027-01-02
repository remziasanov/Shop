<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieCategory;
use App\Http\Controllers\Storefront\PromoLinkController;
use App\Services\Age\AgeGate;
use App\Services\Analytics\TrafficSourceResolver;
use App\Services\Cart\CartService;
use App\Services\Loyalty\ReferralAttribution;
use App\Services\Users\StaffSignInJournal;
use App\Services\Wishlist\WishlistCookie;

/**
 * CK-11: every cookie the shop sets, with its category. The one source of the table of the «Настройки cookie» page, of
 * the privacy policy template and of the help article «cookie» (resources/help/ru). A new cookie of the project must be listed here (architecture test).
 */
final class CookieRegistry
{
    public const XSRF_COOKIE = 'XSRF-TOKEN';

    /** Laravel names the «remember me» cookies `remember_{guard}_{hash}`. */
    public const CUSTOMER_REMEMBER = 'remember_customer_*';

    public const STAFF_REMEMBER = 'remember_web_*';

    /** The cookies of Yandex Metrika (their names start with this). */
    public const METRIKA = '_ym_*';

    /**
     * No settings are read: the policy template is built during a migration.
     *
     * @return list<array{name: string, category: CookieCategory, key: string}>
     */
    public function entries(): array
    {
        $necessary = [
            'session' => (string) config('session.cookie'),
            'xsrf' => self::XSRF_COOKIE,
            'cart' => CartService::COOKIE,
            'consent' => ConsentState::COOKIE,
            'consent_until' => ConsentState::UNTIL_COOKIE,
            'age' => AgeGate::COOKIE,
            'wishlist' => WishlistCookie::NAME,
            'promo' => PromoLinkController::PROMO_COOKIE,
            'promo_link' => PromoLinkController::LINK_COOKIE,
            'promo_seen' => PromoLinkController::SEEN_COOKIE,
            'referral' => ReferralAttribution::COOKIE,
            'remember' => self::CUSTOMER_REMEMBER,
            'staff_remember' => self::STAFF_REMEMBER,
            'staff_device' => StaffSignInJournal::COOKIE,
        ];
        $analytics = ['source' => TrafficSourceResolver::COOKIE, 'metrika' => self::METRIKA];
        $entries = [];

        foreach ($necessary as $key => $name) {
            $entries[] = ['name' => $name, 'category' => CookieCategory::Necessary, 'key' => $key];
        }

        foreach ($analytics as $key => $name) {
            $entries[] = ['name' => $name, 'category' => CookieCategory::Analytics, 'key' => $key];
        }

        return $entries;
    }

    /**
     * The rows of one category, with their descriptions. The shop has no advertising cookie of its own: the category
     * holds only what the pasted code of that category sets.
     *
     * @return list<array{name: string, description: string}>
     */
    public function inCategory(CookieCategory $category): array
    {
        $rows = [];

        foreach ($this->entries() as $entry) {
            if ($entry['category'] === $category) {
                $rows[] = ['name' => $entry['name'], 'description' => __('cookies.registry.'.$entry['key'])];
            }
        }

        if ($category !== CookieCategory::Necessary) {
            $rows[] = ['name' => __('cookies.registry.code_name'), 'description' => __('cookies.registry.code')];
        }

        return $rows;
    }
}
