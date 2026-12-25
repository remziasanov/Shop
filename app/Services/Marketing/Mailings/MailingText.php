<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Services\Notifications\Templates\TemplateText;
use DOMDocument;
use League\CommonMark\CommonMarkConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * ML-15: the texts of a mailing are a small Markdown with a whitelist of variables, checked and rendered with
 * {@see TemplateText}: data, never code (NF-120). Links are replaced by the system links of the mailing.
 */
final class MailingText
{
    public const VARIABLES = ['name', 'shop_name', 'promo_code', 'promo_until', 'promo_value'];

    public const PROMO_VARIABLES = ['promo_code', 'promo_until', 'promo_value'];

    /** Telegram takes bold, italic and links only. */
    private const TELEGRAM_REFUSED = ['ul', 'ol', 'h2', 'h3', 'blockquote', 'hr'];

    public function __construct(
        private readonly TemplateText $text,
        private readonly MailingUrls $urls,
    ) {}

    /**
     * What a text must not contain, as messages for staff. `$markdown` false: a plain line (subject, button).
     *
     * @return list<string>
     */
    public function problems(string $source, bool $markdown = true, bool $telegram = false): array
    {
        $problems = [];

        foreach ($this->text->problems($source, self::VARIABLES, $markdown) as [$key, $parameters]) {
            // Addresses are judged below, by the rules of mailings.
            if ($key !== 'link') {
                $problems[] = __('mailings.errors.'.$key, $parameters);
            }
        }

        if (! $markdown || trim($source) === '') {
            return $problems;
        }

        foreach ($this->documents($source) as $document) {
            foreach ($document->getElementsByTagName('a') as $link) {
                $href = $link->getAttribute('href');

                if (! str_contains($href, 'zzvar') && $this->urls->normalize($href) === null) {
                    $problems[] = __('mailings.errors.link', ['url' => mb_substr($href === '' ? '?' : $href, 0, 80)]);
                }
            }

            foreach ($telegram ? self::TELEGRAM_REFUSED : [] as $element) {
                if ($document->getElementsByTagName($element)->length > 0) {
                    $problems[] = __('mailings.errors.telegram_markup');
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * The destinations of the links of a text, in order.
     *
     * @return list<string>
     */
    public function links(string $source): array
    {
        if (trim($source) === '') {
            return [];
        }

        $links = [];

        foreach ($this->documents($source) as $document) {
            foreach ($document->getElementsByTagName('a') as $link) {
                $href = $link->getAttribute('href');
                $destination = str_contains($href, 'zzvar') ? null : $this->urls->normalize($href);

                if ($destination !== null) {
                    $links[] = $destination;
                }
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, string>  $replacements  {@see key()} of a destination => address to put instead
     */
    public function emailHtml(string $source, array $values, array $replacements): string
    {
        return $this->replaceLinks($this->text->html($source, $values, self::VARIABLES), $replacements);
    }

    public function plain(string $html): string
    {
        return $this->text->plain($html);
    }

    /**
     * @param  array<string, string>  $values
     */
    public function subject(string $source, array $values): string
    {
        return $this->text->subject($source, $values, self::VARIABLES);
    }

    /**
     * Telegram HTML: `b`, `i` and `a`.
     *
     * @param  array<string, string>  $values
     * @param  array<string, string>  $replacements
     */
    public function telegramHtml(string $source, array $values, array $replacements): string
    {
        $html = $this->convert($this->text->markdown($source, $values, self::VARIABLES));
        $config = (new HtmlSanitizerConfig)->withMaxInputLength(100_000)->allowLinkSchemes(['https', 'http'])->allowRelativeLinks()
            ->allowElement('p')->allowElement('br')->allowElement('strong')->allowElement('em')->allowElement('a', ['href']);
        $html = $this->replaceLinks((new HtmlSanitizer($config))->sanitize($html), $replacements);
        $html = strtr($html, ['<strong>' => '<b>', '</strong>' => '</b>', '<em>' => '<i>', '</em>' => '</i>', '<p>' => '', '</p>' => "\n\n", '<br />' => "\n", '<br>' => "\n"]);

        return trim((string) preg_replace(['/[ \t]*\n[ \t]*/', '/\n{3,}/'], ["\n", "\n\n"], $html));
    }

    /** Destinations are compared without their percent encoding, which the converters add. */
    public static function key(string $destination): string
    {
        return rawurldecode($destination);
    }

    /**
     * The second line of defence behind the check at save: a link that may not be in a mailing keeps its words only
     * (ML-18); the others get their system link, or their canonical address.
     *
     * @param  array<string, string>  $replacements
     */
    private function replaceLinks(string $html, array $replacements): string
    {
        return (string) preg_replace_callback('~<a(\s[^>]*)?>(.*?)</a>~s', function (array $m) use ($replacements): string {
            $destination = preg_match('~\shref="([^"]*)"~', $m[1], $href) === 1
                ? $this->urls->normalize(html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : null;

            if ($destination === null) {
                return $m[2];
            }

            $target = $replacements[self::key($destination)] ?? $this->urls->absolute($destination);

            return '<a href="'.htmlspecialchars($target, ENT_QUOTES | ENT_HTML5, 'UTF-8').'">'.$m[2].'</a>';
        }, $html);
    }

    /**
     * The text converted twice, as TemplateText checks it: with the variables marked, so that they are found in
     * addresses, and emptied, because a value that is absent may join the text around it into a link.
     *
     * @return list<DOMDocument>
     */
    private function documents(string $source): array
    {
        return array_map(function (string $replacement) use ($source): DOMDocument {
            $document = new DOMDocument;
            $marked = (string) preg_replace('/\{([A-Za-z_]+)\}/', $replacement, $source);
            @$document->loadHTML('<?xml encoding="UTF-8"><div>'.$this->convert($marked).'</div>', LIBXML_NONET);

            return $document;
        }, ['zzvar$1zz', '']);
    }

    private function convert(string $markdown): string
    {
        return (new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]))
            ->convert($markdown)->getContent();
    }
}
