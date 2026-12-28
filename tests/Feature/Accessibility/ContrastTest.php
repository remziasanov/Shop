<?php

declare(strict_types=1);

use App\Services\Themes\Color;
use App\Services\Themes\ContrastPairs;
use App\Services\Themes\HighContrast;
use App\Services\Themes\ThemeRegistry;
use App\Services\Themes\ThemeResolver;

/**
 * @return list<string> the tile colors of the theme extras
 */
function a11yTiles(array $extras): array
{
    return array_values(array_filter(array_map(Color::normalize(...), (array) ($extras['tileColors'] ?? []))));
}

it('reaches 4.5:1 for texts and 3:1 for borders and icons in every theme with «Повышенный контраст» (AX-14)', function (): void {
    $registry = app(ThemeRegistry::class);
    $resolver = app(ThemeResolver::class);
    $failures = [];

    foreach ($registry->all() as $id => $theme) {
        $resolved = $resolver->resolve($theme);
        $tiles = a11yTiles($resolved->extras);
        ['colors' => $shifted, 'tiles' => $tiles] = app(HighContrast::class)->shift($resolved->colors, $tiles);

        foreach (ContrastPairs::all($shifted, $tiles) as $row) {
            $ratio = Color::contrast($row['fg'], $row['bg']);

            if ($ratio < $row['min']) {
                $failures[] = sprintf('%s %s %s on %s = %.2f', $id, $row['pair'], $row['fg'], $row['bg'], $ratio);
            }
        }
    }

    expect($registry->all())->toHaveCount(51)->and($failures)->toBe([]);
});

it('keeps the hue: a color that already passes is not shifted (AX-14)', function (): void {
    $colors = app(ThemeResolver::class)->resolve(app(ThemeRegistry::class)->default())->colors;
    ['colors' => $shifted] = app(HighContrast::class)->shift($colors);

    expect($shifted['ink'])->toBe(strtoupper($colors['ink']))
        ->and($shifted['onPrimary'])->toBe(strtoupper($colors['onPrimary']));
});
