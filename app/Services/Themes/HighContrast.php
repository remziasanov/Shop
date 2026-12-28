<?php

declare(strict_types=1);

namespace App\Services\Themes;

/**
 * AX-14, D-382: «Повышенный контраст». The theme files are never changed: the failing tokens are shifted when the CSS
 * is built, toward the text color with the hue kept, until every pair of {@see ContrastPairs} holds.
 */
final class HighContrast
{
    /**
     * @param  array<string, string>  $colors  resolved contract colors, the owner's overrides included
     * @param  list<string>  $tiles  extra tile colors of the theme
     * @return array{colors: array<string, string>, tiles: list<string>} after the shift; the colors also hold
     *                                                                   `lineStrong`, `surface2` and `surface3`
     */
    public function shift(array $colors, array $tiles = []): array
    {
        $c = array_map(strtoupper(...), $colors);
        $pages = [$c['bg'], $c['surface']];

        // The text color of the page first: it is what the others are shifted toward.
        $c['ink'] = self::toward($c['ink'], Color::readableOn($c['bg']), $pages, ContrastPairs::TEXT);

        // Soft panels and photo tiles so dark (or light) that even that color fails are moved toward the page.
        $away = Color::readableOn($c['ink']);

        foreach (['surface2' => 0.23, 'surface3' => 0.46] as $name => $share) {
            $c[$name] = self::toward(Color::mix($c['line'], $c['surface'], $share), $c['surface'], [$c['ink']], ContrastPairs::TEXT);
        }

        $c['tile'] = self::toward($c['tile'], $away, [$c['ink']], ContrastPairs::TEXT);
        $tiles = array_values(array_map(fn (string $tile): string => self::toward(strtoupper($tile), $away, [$c['ink']], ContrastPairs::TEXT), $tiles));

        $c['muted'] = self::toward($c['muted'], $c['ink'], array_values(ContrastPairs::backs($c, $tiles)), ContrastPairs::TEXT);

        // Fills that also serve as borders and icons, then the words on them.
        $c['primary'] = self::toward($c['primary'], $c['ink'], $pages, ContrastPairs::GRAPHIC);

        foreach (['primary' => 'onPrimary', 'accent' => 'onAccent'] as $fill => $text) {
            if (Color::contrast($c[$text], $c[$fill]) < ContrastPairs::TEXT) {
                $c[$text] = Color::readableOn($c[$fill]);
            }
        }

        $c['heroInk'] = self::toward($c['heroInk'], Color::readableOn($c['heroBg']), [$c['heroBg']], ContrastPairs::TEXT);
        $c['lineStrong'] = self::toward(Color::mix($c['muted'], $c['line'], 0.17), $c['ink'], $pages, ContrastPairs::GRAPHIC);

        return ['colors' => $c, 'tiles' => $tiles];
    }

    /**
     * The color itself when it reaches the ratio on every background, else mixed toward `$target` in 5 % steps.
     *
     * @param  list<string>  $backs
     */
    private static function toward(string $color, string $target, array $backs, float $min): string
    {
        for ($step = 20; $step >= 0; $step--) {
            $candidate = $step === 20 ? $color : Color::mix($color, $target, $step / 20);

            foreach ($backs as $back) {
                if (Color::contrast($candidate, $back) < $min) {
                    continue 2;
                }
            }

            return $candidate;
        }

        return $target;
    }
}
