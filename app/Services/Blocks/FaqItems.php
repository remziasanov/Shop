<?php

declare(strict_types=1);

namespace App\Services\Blocks;

/**
 * Questions of the shown «Вопросы и ответы» blocks for the one FAQPage object of a page (PB-14): plain text,
 * repeated questions once, at most {@see MAX}.
 */
final class FaqItems
{
    public const MAX = 50;

    /**
     * @param  list<array{question: string, answer: string}>  $items  answers as sanitized HTML
     * @param  list<array{question: string, answer: string}>  $collected  plain-text items of earlier blocks
     * @return list<array{question: string, answer: string}>
     */
    public static function collect(array $items, array $collected = []): array
    {
        $seen = [];

        foreach ($collected as $item) {
            $seen[mb_strtolower($item['question'])] = true;
        }

        foreach ($items as $item) {
            // The question is plain text already: «<» and «>» in it are not markup.
            $question = self::collapse($item['question']);
            $answer = self::plain($item['answer']);
            $key = mb_strtolower($question);

            if (count($collected) >= self::MAX || $question === '' || $answer === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $collected[] = ['question' => $question, 'answer' => $answer];
        }

        return $collected;
    }

    /** Sanitized HTML as readable plain text: block ends become spaces, links their text. */
    public static function plain(string $html): string
    {
        $spaced = preg_replace('~<(br|/p|/li|/h[2-4]|/blockquote|/tr|/td)\b[^>]*>~i', '$0 ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::collapse($text);
    }

    private static function collapse(string $text): string
    {
        return trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $text) ?? '');
    }
}
