<?php

declare(strict_types=1);

namespace App\Support;

/**
 * AX-15: links of formatted text (pages, articles, descriptions) that open a new tab say so to screen readers and
 * carry rel="noopener". The stored text stays as the admin saved it: the addition is made when the page is printed.
 */
final class ContentLinks
{
    public static function mark(string $html): string
    {
        if (! str_contains($html, '_blank')) {
            return $html;
        }

        $note = '<span class="sr-only">'.e(__('a11y.new_tab')).'</span>';

        return (string) preg_replace_callback(
            '~(<a\b[^>]*\btarget\s*=\s*(["\'])_blank\2[^>]*)>(.*?)</a>~is',
            static function (array $match) use ($note): string {
                $open = $match[1];

                if (preg_match('~\brel\s*=\s*["\'][^"\']*noopener~i', $open) !== 1) {
                    $open = preg_match('~\brel\s*=\s*["\']~i', $open) === 1
                        ? (string) preg_replace('~\brel\s*=\s*(["\'])~i', 'rel=$1noopener ', $open, 1)
                        : $open.' rel="noopener"';
                }

                return $open.'>'.$match[3].$note.'</a>';
            },
            $html,
        );
    }
}
