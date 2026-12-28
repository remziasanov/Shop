<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Settings\LegalSettings;
use Illuminate\Support\Carbon;

/**
 * CK-04, D-385: the one place that reads the consent cookie and decides what the visitor allowed. No queries (the
 * settings are cached), and nothing is remembered between calls, so the answer always belongs to the current request.
 *
 * Rules:
 *  - a stored choice (`2.a.m`) is honoured per category in every mode, also with the banner off (CK-12);
 *  - otherwise, in the choice mode only the necessary cookies are allowed;
 *  - otherwise (simple mode) any cookie value means «accepted», and without a banner there is nothing to ask.
 */
final class ConsentState
{
    public const COOKIE = 'cookie_consent';

    /** When the stored choice expires (Unix time), for the «Настройки cookie» page. */
    public const UNTIL_COOKIE = 'cookie_consent_until';

    /**
     * The banner with categories works: the mode, the banner switch and its text.
     */
    public function choiceMode(): bool
    {
        $legal = $this->legal();

        return $legal->cookie_mode === CookieBannerMode::Choice
            && $legal->cookie_banner_enabled
            && trim($legal->cookie_choice_text) !== '';
    }

    /**
     * A banner (of either mode) is in use.
     */
    public function bannerEnabled(): bool
    {
        $legal = $this->legal();

        return $this->choiceMode() || ($legal->cookie_banner_enabled && trim($legal->cookie_banner_text) !== '');
    }

    public function value(): ?string
    {
        $value = request()->cookie(self::COOKIE);

        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : '';
    }

    public function choice(): ?CookieChoice
    {
        return CookieChoice::parse($this->value());
    }

    public function allows(CookieCategory $category): bool
    {
        if ($category === CookieCategory::Necessary) {
            return true;
        }

        $choice = $this->choice();

        if ($choice !== null) {
            return $choice->allows($category);
        }

        if ($this->choiceMode()) {
            return false;
        }

        return $this->value() !== null || ! $this->bannerEnabled();
    }

    /**
     * The category must stay off: refused by a stored choice, or not allowed yet in the choice mode. Unlike
     * {@see allows()}, a simple-mode visitor who has not answered the banner is not refused.
     */
    public function refused(CookieCategory $category): bool
    {
        if ($category === CookieCategory::Necessary) {
            return false;
        }

        $choice = $this->choice();

        return $choice !== null ? ! $choice->allows($category) : $this->choiceMode();
    }

    /**
     * The visitor made a choice that counts in the current mode.
     */
    public function decided(): bool
    {
        return $this->choiceMode() ? $this->choice() !== null : $this->value() !== null;
    }

    public function bannerVisible(): bool
    {
        // CK-07: the settings page has its own form of the same choice.
        return $this->bannerEnabled() && ! $this->decided() && ! request()->routeIs('cookie-settings');
    }

    public function expiresAt(): ?Carbon
    {
        $value = request()->cookie(self::UNTIL_COOKIE);

        if ($this->choice() === null || ! is_string($value) || preg_match('/^\d{1,11}$/D', $value) !== 1) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $value, config('app.timezone'));
    }

    private function legal(): LegalSettings
    {
        return app(LegalSettings::class);
    }
}
