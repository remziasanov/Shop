<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Services\Content\HtmlSanitizer;
use App\Support\MarkdownEscaper;
use DOMDocument;
use League\CommonMark\CommonMarkConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonyHtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * ET-05, ET-06, NF-120: a template is data, never code. Variables are replaced in one pass of `strtr()`, values are
 * escaped, the Markdown subset is turned into sanitised HTML and its plain form for the text part.
 */
final class TemplateText
{
    private const VARIABLE = '/\{([A-Za-z_]+)\}/';

    /**
     * A «<» that would start a raw HTML block: at the start of a line, also behind quote and list markers. Autolinks
     * (`<https://…>`, `<a@b.ru>`) are not tags.
     */
    private const HTML_LINE = '/^((?:[ \t]{0,3}(?:>|(?:[-+*]|\d{1,9}[.)])[ \t]))*[ \t]{0,3})<(?=[A-Za-z\/!?])(?![^\s<>]*[:@][^\s<>]*>)/m';

    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    /**
     * @return list<string> the variable names used in the text
     */
    public function variablesIn(string $source): array
    {
        preg_match_all(self::VARIABLE, $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The subject: raw values, no line breaks or control characters (no extra mail headers).
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $allowed
     */
    public function subject(string $source, array $values, array $allowed): string
    {
        $text = strtr($source, $this->replacements($values, $allowed, false));

        return trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $text), 0, 200));
    }

    /**
     * The values put in as they are, for a text that the caller escapes as a whole (AR-04).
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $allowed
     */
    public function values(string $source, array $values, array $allowed): string
    {
        return strtr($source, $this->replacements($values, $allowed, false));
    }

    /**
     * Markdown with the values escaped for Markdown (and HTML).
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $allowed
     */
    public function markdown(string $source, array $values, array $allowed): string
    {
        // A tag typed by staff is shown as text either way; escaped here, the rest of its lines stays Markdown, so a
        // value put there is not escaped a second time.
        $source = (string) preg_replace(self::HTML_LINE, '$1\\<', $source);

        return strtr($source, $this->replacements($values, $allowed, true));
    }

    /**
     * Sanitised HTML without blank lines: the mail layout parses the result as Markdown again and a blank line would end
     * the HTML block.
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $allowed
     */
    public function html(string $source, array $values, array $allowed): string
    {
        return $this->render($this->markdown($source, $values, $allowed));
    }

    /**
     * The restricted path of every edited or advertising Markdown: whatever the values turned it into, only the allowed
     * tags and link schemes remain.
     */
    public function render(string $markdown): string
    {
        $html = $this->restricted()->sanitize($this->convert($markdown));
        $html = $this->sanitizer->sanitize($html);
        // A protocol-relative address (or its backslash form) leads to another host: the link keeps its words only.
        $html = (string) preg_replace_callback(
            '~\shref="([^"]*)"~',
            fn (array $m): string => preg_match('~^[\x00-\x20]*[/\\\\](?:[/\\\\]|%5c)~i', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1 ? '' : $m[0],
            $html,
        );

        // Relative links have no meaning in a mail.
        $base = rtrim((string) config('app.url'), '/');
        $html = (string) preg_replace('~href="/(?!/)~', 'href="'.$base.'/', $html);

        return trim((string) preg_replace('/\R\s*/u', "\n", $html));
    }

    /** The plain text of {@see html()}; entities stay, the mail renderer decodes them. */
    public function plain(string $html): string
    {
        $text = (string) preg_replace_callback(
            '~<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>~s',
            fn (array $m): string => trim(strip_tags($m[2])) === $m[1] ? $m[2] : $m[2].' ('.$m[1].')',
            $html,
        );
        $text = str_replace('<li>', '<li>- ', $text);
        $text = (string) preg_replace('~<br\s*/?>~', "\n", $text);
        $text = (string) preg_replace('~</(p|li|h2|h3|ul|ol|blockquote)>~', "\$0\n", $text);

        return trim((string) preg_replace('/\n{2,}/', "\n", strip_tags($text)));
    }

    /** The plain form of a Markdown text, for the text part of a letter. */
    public function markdownToPlain(string $markdown): string
    {
        return $this->plain($this->restricted()->sanitize($this->convert($markdown)));
    }

    /**
     * What a template must not contain (ET-05, ET-06): unknown variables, variables inside a link address, pictures,
     * first level headings, links with other schemes.
     *
     * @param  list<string>  $allowed
     * @return list<array{0: string, 1: array<string, string>}> translation key suffix and parameters
     */
    public function problems(string $source, array $allowed, bool $markdown = true): array
    {
        $problems = [];

        foreach (array_diff($this->variablesIn($source), $allowed) as $name) {
            $problems['unknown_variable:'.$name] = ['unknown_variable', ['name' => '{'.$name.'}']];
        }

        if (! $markdown || trim($source) === '') {
            return array_values($problems);
        }

        // Variables are marked, so that they can be found in link addresses; then emptied, because a value that is
        // absent may join the text around it into a picture or a link.
        foreach (['zzvar$1zz', ''] as $replacement) {
            foreach ($this->markupProblems((string) preg_replace(self::VARIABLE, $replacement, $source)) as $code) {
                $problems[$code] = [$code, []];
            }
        }

        return array_values($problems);
    }

    /**
     * @return list<string> problem codes of the converted text
     */
    private function markupProblems(string $markdown): array
    {
        $problems = [];
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8"><div>'.$this->convert($markdown).'</div>', LIBXML_NONET);

        if ($document->getElementsByTagName('img')->length > 0) {
            $problems[] = 'image';
        }

        if ($document->getElementsByTagName('h1')->length > 0) {
            $problems[] = 'heading';
        }

        // Code is not among the allowed tags: it would be sent as nothing.
        if ($document->getElementsByTagName('code')->length > 0 || $document->getElementsByTagName('pre')->length > 0) {
            $problems[] = 'code_block';
        }

        foreach ($document->getElementsByTagName('a') as $link) {
            $href = $link->getAttribute('href');

            if (str_contains($href, 'zzvar')) {
                $problems[] = 'variable_in_link';
            } elseif (preg_match('~^(https:|mailto:|tel:|#|/(?![/\\\\]))~i', $href) !== 1) {
                // An address the converter refuses to link (`javascript:`) leaves an empty one, reported here.
                $problems[] = 'link';
            }
        }

        return $problems;
    }

    private function convert(string $markdown): string
    {
        return (new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 20]))
            ->convert($markdown)->getContent();
    }

    private function restricted(): SymfonyHtmlSanitizer
    {
        $config = (new HtmlSanitizerConfig)
            ->withMaxInputLength(200_000)
            ->allowLinkSchemes(['https', 'mailto', 'tel'])
            ->allowRelativeLinks();

        foreach (['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h2', 'h3', 'blockquote', 'hr'] as $element) {
            $config = $config->allowElement($element);
        }

        return new SymfonyHtmlSanitizer($config->allowElement('a', ['href', 'title']));
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<string>  $allowed
     * @return array<string, string>
     */
    private function replacements(array $values, array $allowed, bool $escape): array
    {
        $map = [];

        foreach ($allowed as $name) {
            $value = $values[$name] ?? '';
            $map['{'.$name.'}'] = $escape ? MarkdownEscaper::inline($value) : $value;
        }

        return $map;
    }
}
