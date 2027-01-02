<?php

declare(strict_types=1);

namespace App\Services\Help;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Markdown of a help article to HTML (HN-10): raw HTML of the file is dropped, unsafe links are refused, headings go one
 * level down (the article title is the `h2`). The result is cached in the file cache under the hash of the file, so a
 * new release replaces it; link labels and cron lines are filled in for the person on every request.
 */
final class HelpRenderer
{
    /** Bumped when the transformation below changes. */
    private const VERSION = 1;

    public function __construct(private readonly HelpLinks $links) {}

    /** HTML of the article for the signed in person. */
    public function html(HelpArticle $article): string
    {
        return $this->present($this->cached($article));
    }

    /** The text without markup, for the search. */
    public function text(HelpArticle $article): string
    {
        $html = strtr($this->cached($article), ['[cron-scheduler]' => '', '[cron-queue]' => '']);
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace(['/\s+/u', '/ ([.,;:!?)»])/u'], [' ', '$1'], $text));
    }

    /** The conversion itself, also used by the guard test on a fixture. */
    public function convert(string $markdown): string
    {
        $html = Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        return (string) preg_replace_callback(
            '/<(\/?)h([1-6])>/',
            fn (array $m): string => '<'.$m[1].'h'.min(6, (int) $m[2] + 1).'>',
            $html,
        );
    }

    private function cached(HelpArticle $article): string
    {
        $path = $article->path();

        return Cache::remember(
            'help.article.'.self::VERSION.'.'.$article->key.'.'.md5_file($path),
            now()->addDays(30),
            fn (): string => $this->convert((string) file_get_contents($path)),
        );
    }

    /** Fills in the links the person may follow and the cron lines of this server. */
    public function present(string $html): string
    {
        $html = (string) preg_replace_callback(
            '/<a href="([^"]*)"([^>]*)>(.*?)<\/a>/s',
            function (array $m): string {
                [$whole, $href, $attributes, $label] = $m;

                if (str_starts_with($href, 'https://')) {
                    return '<a href="'.$href.'"'.$attributes.' target="_blank" rel="noopener noreferrer">'.$label.'</a>';
                }

                if (str_starts_with($href, 'page:') || str_starts_with($href, 'article:')) {
                    $url = $this->links->url(rawurldecode($href));

                    return $url === null ? $label : '<a href="'.e($url).'">'.$label.'</a>';
                }

                // Anything else (a relative path, a plain http address) is not followed.
                return $label;
            },
            $html,
        );

        return strtr($html, [
            '[cron-scheduler]' => e(HelpCronLines::scheduler()),
            '[cron-queue]' => e(HelpCronLines::queue()),
        ]);
    }
}
