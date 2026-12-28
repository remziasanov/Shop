<?php

declare(strict_types=1);

namespace App\Services\Themes;

/**
 * AX-14, TH-08: the pairs of colors that must stay apart in a theme, worked out the way resources/css/app.css derives
 * the tokens from the contract colors: texts at 4.5:1, borders of fields and icons at 3:1.
 */
final class ContrastPairs
{
    public const TEXT = 4.5;

    public const GRAPHIC = 3.0;

    /**
     * The backgrounds the secondary text stands on: page, card, soft panels and the photo tiles.
     *
     * @param  array<string, string>  $colors  resolved contract colors
     * @param  list<string>  $tiles  extra tile colors of the theme
     * @return array<string, string> label => color
     */
    public static function backs(array $colors, array $tiles = []): array
    {
        $backs = [
            'bg' => $colors['bg'],
            'surface' => $colors['surface'],
            'surface2' => $colors['surface2'] ?? Color::mix($colors['line'], $colors['surface'], 0.23),
            'surface3' => $colors['surface3'] ?? Color::mix($colors['line'], $colors['surface'], 0.46),
            'tile' => $colors['tile'],
        ];

        foreach ($tiles as $i => $tile) {
            $backs['tile'.($i + 1)] = $tile;
        }

        return $backs;
    }

    /** `--shop-line-strong`, the border of fields and outline buttons. */
    public static function lineStrong(array $colors): string
    {
        return $colors['lineStrong'] ?? Color::mix($colors['muted'], $colors['line'], 0.17);
    }

    /**
     * @param  array<string, string>  $colors  contract colors; `lineStrong` overrides the derived border color
     * @param  list<string>  $tiles
     * @return list<array{pair: string, fg: string, bg: string, min: float}>
     */
    public static function all(array $colors, array $tiles = []): array
    {
        $pairs = [];
        $add = function (string $pair, string $fg, string $bg, float $min = self::TEXT) use (&$pairs): void {
            $pairs[] = ['pair' => $pair, 'fg' => $fg, 'bg' => $bg, 'min' => $min];
        };

        $add('ink_bg', $colors['ink'], $colors['bg']);
        $add('ink_surface', $colors['ink'], $colors['surface']);
        $add('onPrimary_primary', $colors['onPrimary'], $colors['primary']);
        $add('onAccent_accent', $colors['onAccent'], $colors['accent']);

        if (! isset($colors['muted'], $colors['line'], $colors['tile'], $colors['heroInk'], $colors['heroBg'])) {
            return $pairs;
        }

        foreach (self::backs($colors, $tiles) as $name => $back) {
            $add('muted_'.($name === 'bg' || $name === 'surface' ? $name : (str_starts_with($name, 'tile') ? 'tile' : 'panel')), $colors['muted'], $back);
        }

        $add('heroInk_heroBg', $colors['heroInk'], $colors['heroBg']);
        $add('border_bg', self::lineStrong($colors), $colors['bg'], self::GRAPHIC);
        $add('border_surface', self::lineStrong($colors), $colors['surface'], self::GRAPHIC);
        $add('icon_bg', $colors['primary'], $colors['bg'], self::GRAPHIC);
        $add('icon_surface', $colors['primary'], $colors['surface'], self::GRAPHIC);

        return $pairs;
    }

    /**
     * The failing pairs, the worst ratio of each label once.
     *
     * @param  array<string, string>  $colors
     * @param  list<string>  $tiles
     * @return list<array{pair: string, ratio: float}>
     */
    public static function failures(array $colors, array $tiles = []): array
    {
        $worst = [];

        foreach (self::all($colors, $tiles) as $row) {
            $ratio = Color::contrast($row['fg'], $row['bg']);

            if ($ratio < $row['min'] && (! isset($worst[$row['pair']]) || $ratio < $worst[$row['pair']])) {
                $worst[$row['pair']] = $ratio;
            }
        }

        $failures = [];

        foreach ($worst as $pair => $ratio) {
            $failures[] = ['pair' => $pair, 'ratio' => round($ratio, 2)];
        }

        return $failures;
    }
}
