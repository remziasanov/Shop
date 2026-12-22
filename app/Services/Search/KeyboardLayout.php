<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * Retypes a phrase in the other keyboard layout, ЙЦУКЕН <-> QWERTY (SR-04): «rhjccjdrb» => «кроссовки».
 */
final class KeyboardLayout
{
    /** Keys of the US layout => the character of the Russian layout on the same key. */
    private const KEYS = [
        'q' => 'й', 'w' => 'ц', 'e' => 'у', 'r' => 'к', 't' => 'е', 'y' => 'н', 'u' => 'г', 'i' => 'ш', 'o' => 'щ', 'p' => 'з',
        '[' => 'х', ']' => 'ъ', 'a' => 'ф', 's' => 'ы', 'd' => 'в', 'f' => 'а', 'g' => 'п', 'h' => 'р', 'j' => 'о', 'k' => 'л',
        'l' => 'д', ';' => 'ж', "'" => 'э', 'z' => 'я', 'x' => 'ч', 'c' => 'с', 'v' => 'м', 'b' => 'и', 'n' => 'т', 'm' => 'ь',
        ',' => 'б', '.' => 'ю', '`' => 'ё',
    ];

    public function __construct(private readonly SearchNormalizer $normalizer) {}

    /**
     * The phrase in the other layout, normalized; null when it has no letters, mixes alphabets or does not change.
     */
    public function convert(string $term): ?string
    {
        // Not the normalized text: «ё» is a key of its own (`), which normalization would turn into «е».
        $text = mb_strtolower(trim($term), 'UTF-8');
        $letters = preg_replace('/\P{L}+/u', '', $text) ?? '';

        if ($letters === '') {
            return null;
        }

        if (preg_match('/^[a-z]+$/', $letters) === 1) {
            $converted = strtr($text, self::KEYS);
        } elseif (preg_match('/^[а-яё]+$/u', $letters) === 1) {
            $converted = strtr($text, array_flip(self::KEYS));
        } else {
            return null;
        }

        $converted = $this->normalizer->normalize($converted);

        return $converted === '' || $converted === $this->normalizer->normalize($term) ? null : $converted;
    }
}
