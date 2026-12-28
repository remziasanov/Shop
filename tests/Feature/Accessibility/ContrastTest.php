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

const A11Y_CONTRAST_START = '<!-- contrast:start -->';
const A11Y_CONTRAST_END = '<!-- contrast:end -->';

/** The table of the themes (AX-14, AX-15, AX-19), worked out from the theme files; they are only read. */
function a11yContrastReport(): string
{
    $resolver = app(ThemeResolver::class);
    $rows = [];
    $weakLinks = [];

    foreach (app(ThemeRegistry::class)->all() as $id => $theme) {
        $resolved = $resolver->resolve($theme);
        $tiles = a11yTiles($resolved->extras);
        ['colors' => $shifted, 'tiles' => $shiftedTiles] = app(HighContrast::class)->shift($resolved->colors, $tiles);

        $failing = array_map(
            fn (array $row): string => __('themes.admin.contrast_pairs.'.$row['pair']).' '.number_format($row['ratio'], 2, ',', ''),
            ContrastPairs::failures($resolved->colors, $tiles),
        );
        $link = Color::contrast($resolved->colors['primary'], $resolved->colors['ink']);
        $left = count(ContrastPairs::failures($shifted, $shiftedTiles));

        if ($link < ContrastPairs::GRAPHIC) {
            $weakLinks[] = '`'.$id.'`';
        }

        $rows[] = '| `'.$id.'` | '.($failing === [] ? 'нет' : implode('; ', $failing)).' | '.number_format($link, 2, ',', '').' | '.($left === 0 ? 'все пары проходят' : 'не проходят: '.$left).' |';
    }

    return "| Тема | Пары ниже порога (худшее значение) | Ссылка к тексту | С «Повышенным контрастом» |\n|---|---|---|---|\n"
        .implode("\n", $rows)
        ."\n\nЦвет ссылки отличается от цвета текста меньше чем 3:1 (AX-15, помогает «Подчёркивать ссылки в тексте»): "
        .($weakLinks === [] ? 'таких тем нет' : implode(', ', $weakLinks).' ('.count($weakLinks).')').'.';
}

it('keeps the contrast table of the themes in docs/ACCESSIBILITY.md current (AX-14, AX-15, AX-19)', function (): void {
    $file = base_path('docs/ACCESSIBILITY.md');
    $document = (string) file_get_contents($file);
    $block = A11Y_CONTRAST_START."\n".a11yContrastReport()."\n".A11Y_CONTRAST_END;
    $pattern = '/'.preg_quote(A11Y_CONTRAST_START, '/').'.*?'.preg_quote(A11Y_CONTRAST_END, '/').'/s';

    expect(preg_match($pattern, $document))->toBe(1);

    // UPDATE_A11Y_CONTRAST=1 rewrites the block after an intended change of a theme or of the pairs.
    if (getenv('UPDATE_A11Y_CONTRAST') === '1') {
        file_put_contents($file, (string) preg_replace_callback($pattern, fn (): string => $block, $document));
        $document = (string) file_get_contents($file);
    }

    expect($document)->toContain($block);
});
