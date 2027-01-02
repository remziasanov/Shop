<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\HelpCenter;
use App\Models\User;
use App\Services\Help\Feature;
use App\Services\Help\FeatureCatalog;
use App\Services\Help\HelpSearch;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;

/**
 * HN-11: the header search also finds settings pages and tabs, functions and help articles. Records are searched as
 * before (the default provider). Only what the person may open; no query of its own (NF-190).
 */
final class HelpSearchProvider extends DefaultGlobalSearchProvider
{
    private const PER_GROUP = 8;

    public function getResults(string $query): GlobalSearchResults
    {
        $results = parent::getResults($query) ?? GlobalSearchResults::make();
        $user = auth()->user();

        if (! $user instanceof User) {
            return $results;
        }

        $search = app(HelpSearch::class);
        $words = $search->words($query);

        if ($words === []) {
            return $results;
        }

        $settings = array_map(
            fn (array $row): GlobalSearchResult => new GlobalSearchResult($row['title'], $row['url'], [
                __('help_center.search.where') => $row['page'],
            ]),
            array_slice($search->settings($query), 0, self::PER_GROUP),
        );

        if ($settings !== []) {
            $results->category(__('help_center.search.groups.settings'), $settings);
        }

        $features = array_filter(
            app(FeatureCatalog::class)->visibleTo($user),
            fn (Feature $feature): bool => $search->matches($feature->title().' '.$feature->description(), $words),
        );
        $features = array_map(
            fn (Feature $feature): GlobalSearchResult => new GlobalSearchResult($feature->title(), $feature->url(), [
                __('help_center.search.where') => $feature->location(),
            ]),
            array_values(array_slice($features, 0, self::PER_GROUP)),
        );

        if ($features !== []) {
            $results->category(__('help_center.search.groups.features'), $features);
        }

        $articles = array_map(
            fn (array $row): GlobalSearchResult => new GlobalSearchResult(
                $row['article']->title(),
                HelpCenter::getUrl(['article' => $row['article']->key]),
                [__('help_center.search.section') => $row['article']->groupLabel()],
            ),
            array_slice($search->articles($query), 0, self::PER_GROUP),
        );

        if ($articles !== []) {
            $results->category(__('help_center.search.groups.help'), $articles);
        }

        return $results;
    }
}
