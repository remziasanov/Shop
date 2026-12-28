<?php

declare(strict_types=1);

namespace App\Services\Themes;

/**
 * AX-07, AX-14, AX-15: the CSS of the visible accessibility settings of the storefront. Nothing is printed for a
 * setting that is off, so the look without them is untouched.
 */
final class AccessibilityCss
{
    /** Share of the hint color of Telegram in the secondary text of the Mini App (the rest is its text color). */
    private const TELEGRAM_HINT_SHARE = 40;

    public function __construct(private readonly HighContrast $contrast) {}

    /**
     * @param  list<string>  $tiles
     * @return array{colors: array<string, string>, tiles: list<string>} the theme colors with the contrast setting
     */
    public function shift(ResolvedTheme $theme, array $tiles): array
    {
        return $this->contrast->shift($theme->colors, $tiles);
    }

    /**
     * Rules added after the theme tokens of a page with «Повышенный контраст».
     *
     * @param  array<string, string>  $colors  the shifted colors
     */
    public function contrastRules(array $colors): string
    {
        $c = array_map(strtolower(...), $colors);

        return ':root{--shop-line-strong: '.$c['lineStrong'].';--shop-line-heavy: '.$c['lineStrong'].';--shop-faint: '.$c['lineStrong'].';'
            .'--shop-surface-2: '.$c['surface2'].';--shop-surface-3: '.$c['surface3'].';}'
            .'::placeholder{color:var(--shop-muted);opacity:1}'
            // TM-04: Telegram sets the page colors on <html> itself; only !important reaches over them.
            .'html[data-tg]{--shop-muted: color-mix(in srgb, var(--tg-theme-hint-color, '.$c['muted'].') '.self::TELEGRAM_HINT_SHARE.'%, var(--shop-ink)) !important;'
            .'--shop-line-strong: var(--shop-muted);--shop-line-heavy: var(--shop-muted);--shop-faint: var(--shop-muted);}';
    }

    /** AX-15: links inside running text; menus, buttons and tiles are not touched. */
    public function underlineRules(): string
    {
        $links = 'footer li a,footer p a,main p a,main dd a,main td a,[data-cookie-banner] p a,[data-collapse] label a';

        return ':is('.$links.'):not([class*="bg-"]):not([class*="border-"]){text-decoration-line:underline;text-underline-offset:2px}';
    }

    /** AX-07: a wider ring with a second contour of the page color, the same on light and dark parts. */
    public function focusRules(): string
    {
        // A heading or other target that only receives the focus from a script (tabindex -1) gets no ring; a label is ringed
        // only for the choice whose own input is visually hidden.
        return ':focus-visible:not([tabindex="-1"]),label:has(input.sr-only:focus-visible){outline:3px solid var(--shop-ink)!important;outline-offset:2px!important;'
            .'box-shadow:0 0 0 7px var(--shop-bg)!important}';
    }
}
