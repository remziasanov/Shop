<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Pages\HelpCenter;
use App\Services\Help\HelpArticle;
use App\Services\Help\HelpArticles;
use App\Settings\HelpSettings;
use Illuminate\Support\Facades\Lang;

/**
 * Renders the HN-07 block above the content of a page that uses {@see HasPageHelp} (a render hook of the panel), with
 * «Подробнее в справке» when an article is about the page and the person may read it (HN-10). Only settings are read
 * (NF-184).
 */
final class PageHelp
{
    /** @param array<int, string> $scopes the classes of the page that renders */
    public static function render(array $scopes): string
    {
        foreach ($scopes as $page) {
            if (! class_exists($page) || ! in_array(HasPageHelp::class, class_uses_recursive($page), true)) {
                continue;
            }

            $key = 'help_pages.'.$page::helpPageId().'.intro';

            if (! app(HelpSettings::class)->hints_enabled || ! Lang::has($key)) {
                return '';
            }

            return view('filament.partials.page-help', [
                'id' => $page::helpPageId(),
                'lines' => (array) __($key),
                'links' => self::articleLinks($page),
            ])->render();
        }

        return '';
    }

    /**
     * @param  class-string  $page
     * @return list<array{title: string, url: string}>
     */
    private static function articleLinks(string $page): array
    {
        $articles = app(HelpArticles::class);

        if (! $articles->enabled()) {
            return [];
        }

        return array_map(
            fn (HelpArticle $article): array => ['title' => $article->title(), 'url' => HelpCenter::getUrl(['article' => $article->key])],
            $articles->about($page),
        );
    }
}
