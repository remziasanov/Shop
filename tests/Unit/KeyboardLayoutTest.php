<?php

declare(strict_types=1);

use App\Services\Search\KeyboardLayout;
use App\Services\Search\SearchNormalizer;

function keyboardLayout(): KeyboardLayout
{
    return new KeyboardLayout(new SearchNormalizer);
}

it('converts both ways, including the punctuation keys (SR-04)', function (string $typed, string $expected): void {
    expect(keyboardLayout()->convert($typed))->toBe($expected);
})->with([
    'latin to cyrillic' => ['rhjccjdrb', 'кроссовки'],
    'upper case and spaces' => ['  Rhtckj  JABCYJT ', 'кресло офисное'],
    'cyrillic to latin' => ['фззду', 'apple'],
    'bracket and quote keys' => ["[jk'", 'холэ'],
    'semicolon, comma, dot, backtick' => [';`k,.', 'желбю'],
    'ё typed as a letter' => ['ё]', '`]'],
]);

it('does not convert mixed alphabets or text without letters (SR-04)', function (string $typed): void {
    expect(keyboardLayout()->convert($typed))->toBeNull();
})->with(['rhjссовки', 'iphone чехол', '12345', '[];', '']);
