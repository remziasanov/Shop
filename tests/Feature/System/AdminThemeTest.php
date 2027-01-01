<?php

declare(strict_types=1);

use Filament\Facades\Filament;

/*
 * The admin's own Blade templates use Tailwind utilities, which Filament's prebuilt stylesheet does not contain:
 * the panel therefore has its own Vite theme (D-428).
 */

const ADMIN_THEME = 'resources/css/filament/admin/theme.css';

it('gives the admin panel its own Vite theme', function (): void {
    expect(Filament::getPanel('admin')->getViteTheme())->toBe(ADMIN_THEME)
        ->and(is_file(base_path(ADMIN_THEME)))->toBeTrue()
        ->and((string) file_get_contents(base_path('vite.config.js')))->toContain("'".ADMIN_THEME."'");
});

it('builds the theme with the utilities of the admin templates', function (): void {
    $manifest = public_path('build/manifest.json');

    if (! is_file($manifest)) {
        $this->markTestSkipped('No Vite build (public/build/manifest.json): run npm run build to check the theme CSS.');
    }

    $entries = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);

    expect($entries)->toHaveKey(ADMIN_THEME);

    $css = (string) file_get_contents(public_path('build/'.$entries[ADMIN_THEME]['file']));
    $classes = ['px-3', 'py-2', 'w-full', 'divide-y', 'space-y-4', 'grid-cols-2', 'text-sm', 'text-gray-500', 'fi-btn'];

    $missing = array_values(array_filter(
        $classes,
        fn (string $class): bool => preg_match('/\.'.preg_quote($class, '/').'(?![\w\\\\-])/', $css) !== 1,
    ));

    expect($missing)->toBe([]);
});
