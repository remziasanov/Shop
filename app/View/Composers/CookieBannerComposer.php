<?php

declare(strict_types=1);

namespace App\View\Composers;

use App\Services\Consent\ConsentState;
use App\Services\Content\MenuService;
use App\Settings\LegalSettings;
use Illuminate\Contracts\View\View;
use Throwable;

/**
 * Data of the cookie consent banner (SF-08, CK-05): shown only while the visitor has not answered it.
 */
class CookieBannerComposer
{
    public function __construct(
        private readonly LegalSettings $legal,
        private readonly MenuService $menus,
        private readonly ConsentState $consent,
    ) {}

    public function compose(View $view): void
    {
        $show = $this->consent->bannerVisible();
        $choice = $show && $this->consent->choiceMode();

        $view->with([
            'cookieBannerShow' => $show,
            'cookieBannerChoice' => $choice,
            'cookieBannerText' => $show ? ($choice ? $this->legal->cookie_choice_text : $this->legal->cookie_banner_text) : '',
            'cookiePolicyUrl' => $show ? $this->policyUrl() : null,
        ]);
    }

    /**
     * Policy link from the cached menus (no query per request); null while the page is not active.
     */
    private function policyUrl(): ?string
    {
        try {
            return $this->menus->all()['privacy']['url'] ?? null;
        } catch (Throwable) {
            return null;
        }
    }
}
