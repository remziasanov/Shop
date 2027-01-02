<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Filament\Pages\MailTemplates;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;

/**
 * Searches settings pages and tabs, functions and help articles (HN-10, HN-11) in PHP. The lists come from classes,
 * registries and lang/ru, are kept in the file cache and never touch the database (NF-190); what the person may open is
 * decided per request by the pages' own `canAccess()`.
 */
final class HelpSearch
{
    private const FRAGMENT = 160;

    public function __construct(
        private readonly HelpArticles $articles,
        private readonly HelpRenderer $renderer,
    ) {}

    /**
     * Settings pages and their tabs matching the words; only those the person may open.
     *
     * @return list<array{title: string, url: string, page: string}>
     */
    public function settings(string $query): array
    {
        $words = $this->words($query);

        if ($words === []) {
            return [];
        }

        $found = [];

        foreach ($this->pages() as $entry) {
            /** @var class-string<Page> $page */
            $page = $entry['page'];

            if ($this->matches($entry['haystack'], $words) && $page::canAccess()) {
                $found[] = [
                    'title' => $entry['title'],
                    'url' => SettingsTabs::url($page, $entry['tab']),
                    'page' => $entry['location'],
                ];
            }
        }

        return $found;
    }

    /**
     * Help articles matching the words, with a fragment of the text around the first match; title matches first.
     *
     * @return list<array{article: HelpArticle, fragment: string}>
     */
    public function articles(string $query): array
    {
        $words = $this->words($query);

        if ($words === [] || ! $this->articles->enabled()) {
            return [];
        }

        $byTitle = $byText = [];
        $texts = $this->texts();

        foreach ($this->articles->visible() as $key => $article) {
            $text = $texts[$key];
            $title = $this->normalize($article->title());

            if (! $this->matches($title.' '.$this->normalize($text), $words)) {
                continue;
            }

            $row = ['article' => $article, 'fragment' => $this->fragment($text, $words)];

            if ($this->matches($title, $words)) {
                $byTitle[] = $row;
            } else {
                $byText[] = $row;
            }
        }

        return [...$byTitle, ...$byText];
    }

    /** @return list<string> lower case words of the request, «ё» read as «е» */
    public function words(string $query): array
    {
        $words = preg_split('/\s+/u', $this->normalize($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $word): bool => mb_strlen($word) > 1));
    }

    /** @param list<string> $words */
    public function matches(string $haystack, array $words): bool
    {
        $haystack = $this->normalize($haystack);

        foreach ($words as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return $words !== [];
    }

    private function normalize(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower($text));
    }

    /**
     * One entry per settings page and per tab.
     *
     * @return list<array{page: class-string<Page>, tab: string|null, title: string, location: string, haystack: string}>
     */
    public function pages(): array
    {
        return Cache::remember('help.search.pages.'.HelpFingerprint::value(), now()->addDays(7), function (): array {
            $entries = [];

            foreach (Filament::getPanel('admin')->getPages() as $page) {
                if (! str_starts_with($page, 'App\\Filament\\Pages\\Settings\\') && $page !== MailTemplates::class) {
                    continue;
                }

                $title = (string) $page::getNavigationLabel();
                $location = (string) __('help_center.search.location', ['page' => $title]);
                $intro = method_exists($page, 'helpPageId') && Lang::has('help_pages.'.$page::helpPageId().'.intro')
                    ? implode(' ', (array) __('help_pages.'.$page::helpPageId().'.intro'))
                    : '';

                $entries[] = ['page' => $page, 'tab' => null, 'title' => $title, 'location' => $location, 'haystack' => $title.' '.$intro];

                foreach (SettingsTabs::TABS[$page] ?? [] as $labelKey) {
                    $label = (string) __($labelKey);
                    $entries[] = ['page' => $page, 'tab' => $labelKey, 'title' => $label, 'location' => $location, 'haystack' => $title.' '.$label];
                }
            }

            return $entries;
        });
    }

    /** @return array<string, string> article key => plain text */
    private function texts(): array
    {
        return Cache::remember('help.search.texts.'.HelpFingerprint::value(), now()->addDays(7), function (): array {
            return array_map(fn (HelpArticle $article): string => $this->renderer->text($article), $this->articles->all());
        });
    }

    /** @param list<string> $words */
    private function fragment(string $text, array $words): string
    {
        $haystack = $this->normalize($text);
        $at = null;

        foreach ($words as $word) {
            $position = mb_strpos($haystack, $word);

            if ($position !== false && ($at === null || $position < $at)) {
                $at = $position;
            }
        }

        $start = max(0, ($at ?? 0) - 40);
        $fragment = trim(mb_substr($text, $start, self::FRAGMENT));

        return ($start > 0 ? '…' : '').$fragment.($start + self::FRAGMENT < mb_strlen($text) ? '…' : '');
    }
}
