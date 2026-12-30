<?php

declare(strict_types=1);

use App\Services\Themes\Color;
use App\Services\Themes\ThemeCss;
use App\Services\Themes\ThemeRegistry;
use App\Services\Themes\ThemeResolver;

it('writes the buttons of the cart notices on the deep warning colour, readable in every theme (AX-02)', function (): void {
    $view = (string) file_get_contents(resource_path('views/livewire/storefront/cart-page.blade.php'));

    expect(substr_count($view, 'bg-warn-deep px-4 py-2 text-sm font-medium text-on-solid'))->toBe(2)
        ->and($view)->not->toContain('bg-warn-solid');

    // Both tokens are fixed: the text of the button against its fill, as app.css declares them.
    $css = (string) file_get_contents(resource_path('css/app.css'));
    preg_match('/--shop-warn-deep: oklch\(([\d.]+)% ([\d.]+) ([\d.]+)\);/', $css, $deep);
    preg_match('/--shop-on-solid: (#fff);/', $css, $text);
    // The same conversion the theme CSS uses for the sRGB values of the status tokens (ThemeCss::STATUS_TEXT).
    $fill = (string) (new ReflectionMethod(Color::class, 'fromOklch'))->invoke(null, (float) $deep[1] / 100, (float) $deep[2], (float) $deep[3]);

    expect($text[1] ?? null)->toBe('#fff')->and(Color::contrast('#FFFFFF', $fill))->toBeGreaterThanOrEqual(4.5);

    // No theme re-points either of them.
    foreach (app(ThemeRegistry::class)->all() as $theme) {
        $printed = app(ThemeCss::class)->assets(app(ThemeResolver::class)->resolve($theme))['css'];

        expect($printed)->not->toContain('--shop-warn-deep:')->not->toContain('--shop-on-solid:');
    }
});
