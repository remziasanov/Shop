<?php

declare(strict_types=1);

namespace App\Services\Blocks;

use App\Enums\BlockPlace;
use App\Services\Content\HtmlSanitizer;
use App\Services\Home\HomeImages;
use App\Services\Home\HomeLink;

/**
 * Server-side whitelist of block data (PB-02, PB-07): types the place does not allow and unknown fields are dropped,
 * numbers are clamped, ids are integers, links and rich text are cleaned. Only the fields present in the input are
 * returned, so a hidden form field does not appear with a made-up value. The raw «HTML» block is kept as is (its own
 * right protects it, PB-06).
 */
final class BlockSchema
{
    public const FAQ_ITEMS = 30;

    public const FAQ_QUESTION = 300;

    public const FAQ_ANSWER = 5000;

    public const COLLECTION_TILES = 12;

    private const SOURCES = ['hits', 'new', 'discounted', 'category', 'manual', 'collection'];

    private const SORTS = ['default', 'price_asc', 'price_desc', 'new'];

    private const POST_COUNTS = [3, 6, 9];

    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    /**
     * @param  array<int|string, mixed>  $blocks
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public function clean(BlockPlace $place, array $blocks): array
    {
        $clean = [];

        foreach ($blocks as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;

            if (! is_string($type) || ! $place->allows($type)) {
                continue;
            }

            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $clean[] = ['type' => $type, 'data' => $this->data($type, $data)];
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function data(string $type, array $data): array
    {
        $rules = ['visible' => $this->flag(...)] + match ($type) {
            'banner' => $this->slideRules(),
            'slider' => [
                'autoplay' => $this->flag(...),
                'interval' => fn (mixed $v): ?int => $this->number($v, 2, 60),
                'slides' => fn (mixed $v): array => $this->rows($v, 10, $this->slideRules()),
            ],
            'categories' => [
                'title' => $this->line(150),
                'mode' => $this->oneOf(['auto', 'selected'], 'auto'),
                'categories' => fn (mixed $v): array => $this->ids($v),
                'max_count' => fn (mixed $v): ?int => $this->number($v, 1, 24),
            ],
            'products' => [
                'title' => $this->line(150),
                'source' => $this->oneOf(self::SOURCES, 'hits'),
                'category_id' => fn (mixed $v): ?int => $this->id($v),
                'collection_id' => fn (mixed $v): ?int => $this->id($v),
                'product_ids' => fn (mixed $v): array => $this->ids($v),
                'limit' => fn (mixed $v): ?int => $this->number($v, 1, 24),
                'sort' => $this->oneOf(self::SORTS, 'default'),
                'show_all' => $this->flag(...),
            ],
            'text' => ['title' => $this->line(150), 'content' => $this->html(...)],
            'advantages' => [
                'items' => fn (mixed $v): array => $this->rows($v, 12, [
                    'icon' => $this->line(50),
                    'title' => $this->line(100),
                    'text' => $this->line(300),
                ]),
            ],
            'image' => [
                'image' => fn (mixed $v): ?array => HomeImages::normalize($v),
                'image_alt' => $this->line(200),
                'caption' => $this->line(300),
                'link' => fn (mixed $v): ?string => HomeLink::clean($v),
            ],
            'faq' => ['title' => $this->line(150), 'open_first' => $this->flag(...), 'json_ld' => $this->flag(...), 'items' => fn (mixed $v): array => $this->questions($v)],
            'posts' => [
                'title' => $this->line(150),
                'rubric_id' => fn (mixed $v): ?int => $this->id($v),
                'count' => fn (mixed $v): int => in_array((int) $v, self::POST_COUNTS, true) ? (int) $v : self::POST_COUNTS[0],
                'show_all' => $this->flag(...),
            ],
            'collections' => [
                'title' => $this->line(150),
                'mode' => $this->oneOf(['selected', 'all'], 'all'),
                'collection_ids' => fn (mixed $v): array => array_slice($this->ids($v), 0, self::COLLECTION_TILES),
                'show_all' => $this->flag(...),
            ],
            default => ['html' => fn (mixed $v): string => is_string($v) ? $v : ''],
        };

        return $this->only($data, $rules);
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    private function slideRules(): array
    {
        return [
            'title' => $this->line(150),
            'subtitle' => $this->line(300),
            'image_alt' => $this->line(200),
            'image' => fn (mixed $v): ?array => HomeImages::normalize($v),
            'image_mobile' => fn (mixed $v): ?array => HomeImages::normalize($v),
            'button_text' => $this->line(60),
            'button_link' => fn (mixed $v): ?string => HomeLink::clean($v),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, callable(mixed): mixed>  $rules
     * @return array<string, mixed>
     */
    private function only(array $data, array $rules): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (isset($rules[$key])) {
                $clean[$key] = $rules[$key]($value);
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, callable(mixed): mixed>  $rules
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $value, int $max, array $rules): array
    {
        $rows = [];

        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row) && count($rows) < $max) {
                $rows[] = $this->only($row, $rules);
            }
        }

        return $rows;
    }

    /**
     * PB-11: an item without a question or an answer is not saved.
     *
     * @return list<array{question: string, answer: string}>
     */
    private function questions(mixed $value): array
    {
        $items = [];

        foreach (is_array($value) ? $value : [] as $item) {
            if (! is_array($item) || count($items) >= self::FAQ_ITEMS) {
                continue;
            }

            $question = is_string($item['question'] ?? null) ? trim(mb_substr($item['question'], 0, self::FAQ_QUESTION)) : '';
            $answer = is_string($item['answer'] ?? null) ? $this->sanitizer->sanitize($item['answer']) : '';
            $length = mb_strlen(FaqItems::plain($answer));

            if ($question !== '' && $length > 0 && $length <= self::FAQ_ANSWER) {
                $items[] = ['question' => $question, 'answer' => $answer];
            }
        }

        return $items;
    }

    private function flag(mixed $value): bool
    {
        return (bool) $value;
    }

    private function number(mixed $value, int $min, int $max): ?int
    {
        return is_numeric($value) ? max($min, min($max, (int) $value)) : null;
    }

    private function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return list<int> */
    private function ids(mixed $value): array
    {
        $ids = [];

        foreach (is_array($value) ? $value : [] as $id) {
            if (($id = $this->id($id)) !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function line(int $max): \Closure
    {
        return fn (mixed $value): ?string => is_string($value) ? mb_substr($value, 0, $max) : null;
    }

    /** @param  list<string>  $allowed */
    private function oneOf(array $allowed, string $default): \Closure
    {
        return fn (mixed $value): string => is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    private function html(mixed $value): string
    {
        return is_string($value) ? $this->sanitizer->sanitize($value) : '';
    }
}
