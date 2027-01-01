<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\Help\Feature;
use App\Services\Help\FeatureCatalog;
use App\Services\Help\FeatureDependency;
use App\Settings\HelpSettings;
use Closure;
use Filament\Schemas\Components\Text;

/**
 * HN-06: «Функция включена / выключена» and what it still needs, above the fields of the tab or section of a function.
 * One line per tab or section: pass all its functions at once. Hidden while the hints are off (HN-01). Reads only
 * settings (NF-184), except what the page itself passes in $extra.
 */
final class FeatureStatus
{
    /**
     * @param  string|list<string>  $keys  keys of {@see FeatureCatalog}
     * @param  (Closure(): list<string>)|null  $extra  what else the function lacks, shown as notes
     */
    public static function make(string|array $keys, ?Closure $extra = null): Text
    {
        $keys = (array) $keys;

        return Text::make(fn (): string => self::text($keys, $extra))
            ->color(fn (): string => self::color($keys))
            ->visible(fn (): bool => app(HelpSettings::class)->hints_enabled)
            ->columnSpanFull();
    }

    /** @param list<string> $keys */
    private static function text(array $keys, ?Closure $extra): string
    {
        $features = self::features($keys);
        $parts = [];

        if (count($features) === 1) {
            $feature = $features[0];
            $unmet = $feature->unmet();
            $parts[] = __('help_features.status.'.match (true) {
                ! $feature->isOn() => 'off',
                $unmet === [] => 'on',
                default => 'blocked',
            });

            if ($unmet !== []) {
                $parts[] = __('help_features.status.needs', ['list' => self::list($unmet)]).'.';
            }
        } else {
            foreach (['on' => true, 'off' => false] as $state => $on) {
                $names = array_map(
                    fn (Feature $f): string => self::quoted($f->title()),
                    array_filter($features, fn (Feature $f): bool => $f->isOn() === $on),
                );

                if ($names !== []) {
                    $parts[] = __('help_features.status.'.$state.'_list', ['names' => implode(', ', $names)]);
                }
            }

            foreach ($features as $feature) {
                if ($feature->unmet() !== []) {
                    $parts[] = __('help_features.status.needs_named', ['name' => self::quoted($feature->title()), 'list' => self::list($feature->unmet())]).'.';
                }
            }
        }

        // Conditions that do not stop the function but change what it does; the ones the shop cannot check are on the
        // «Что можно включить» page only.
        $notes = [];

        foreach ($features as $feature) {
            foreach ($feature->dependencies as $dependency) {
                if (! $dependency->blocking && $dependency->checkable() && ! $dependency->met()) {
                    $notes[] = $dependency->text();
                }
            }
        }

        if ($notes !== []) {
            $parts[] = __('help_features.status.note', ['list' => implode('; ', $notes)]).'.';
        }

        if ($extra !== null) {
            array_push($parts, ...$extra());
        }

        return implode(' ', $parts);
    }

    /** @param list<string> $keys */
    private static function color(array $keys): string
    {
        $features = self::features($keys);

        if (array_filter($features, fn (Feature $f): bool => $f->isOn() && $f->unmet() !== []) !== []) {
            return 'warning';
        }

        return array_filter($features, fn (Feature $f): bool => $f->isOn()) !== [] ? 'success' : 'gray';
    }

    /**
     * @param  list<string>  $keys
     * @return list<Feature>
     */
    private static function features(array $keys): array
    {
        $catalog = app(FeatureCatalog::class);

        return array_map(fn (string $key): Feature => $catalog->find($key), $keys);
    }

    /** @param list<FeatureDependency> $dependencies */
    private static function list(array $dependencies): string
    {
        return implode('; ', array_map(fn (FeatureDependency $d): string => $d->text(), $dependencies));
    }

    /**
     * A title in quotes, once: «С этим покупают» already carries its own; quotes inside a title become the inner kind
     * («Правила „если — то“»), as Russian typography nests them.
     */
    private static function quoted(string $title): string
    {
        if (str_starts_with($title, '«') && str_ends_with($title, '»') && mb_substr_count($title, '«') === 1) {
            return $title;
        }

        return __('help_features.status.name', ['name' => strtr($title, ['«' => '„', '»' => '“'])]);
    }
}
