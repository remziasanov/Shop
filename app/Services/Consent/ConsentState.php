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
 * Rules, in the order of CK-04:
 *  - without a banner (switched off or without a text) nothing is asked and everything is allowed, whatever the cookie;
 *  - a stored choice (`2.a.m`) is honoured per category in both modes (CK-12);
 *  - otherwise, in the choice mode only the necessary cookies are allowed;
 *  - otherwise (simple mode) a value that looks like the choice format but does not parse (cut, spoiled, a future
 *    version) is no choice, exactly as without the cookie; any other value means «accepted».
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
        if ($category === CookieCategory::Necessary || ! $this->bannerEnabled()) {
            return true;
        }

        $choice = $this->choice();

        if ($choice !== null) {
            return $choice->allows($category);
        }

        return ! $this->choiceMode() && $this->agreed();
    }

    /**
     * The category must stay off: refused by a stored choice, or not allowed yet in the choice mode. Unlike
     * {@see allows()}, a simple-mode visitor who has not answered the banner is not refused.
     */
    public function refused(CookieCategory $category): bool
    {
        if ($category === CookieCategory::Necessary || ! $this->bannerEnabled()) {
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
        return $this->choice() !== null || (! $this->choiceMode() && $this->agreed());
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

    /**
     * The plain agreement of the simple mode (`1`, or any other value outside the choice format, as before stage 35).
     * Anything that starts like a versioned choice (`2.`, `3.`) is never read as an agreement.
     */
    private function agreed(): bool
    {
        $value = $this->value();

        return $value !== null && preg_match('/^\d+\./', $value) !== 1;
    }

    private function legal(): LegalSettings
    {
        return app(LegalSettings::class);
    }
}
