<?php

declare(strict_types=1);

use App\Services\Cart\QuickOrderParser;

/*
 * QO-02: «артикул количество» with every separator.
 */

it('splits a line by a space, a tab, a semicolon or a comma (QO-02)', function (string $line, string $sku, ?int $qty): void {
    $row = app(QuickOrderParser::class)->line($line);

    expect($row['sku'])->toBe($sku)->and($row['qty'])->toBe($qty);
})->with([
    'space' => ['AB-1 5', 'AB-1', 5],
    'spaces' => ['  AB-1    5  ', 'AB-1', 5],
    'tab' => ["AB-1\t5", 'AB-1', 5],
    'semicolon' => ['AB-1;5', 'AB-1', 5],
    'semicolon with a space' => ['AB-1; 5;', 'AB-1', 5],
    'comma' => ['AB-1,5', 'AB-1', 5],
    'non-breaking space' => ["AB-1\u{00A0}5", 'AB-1', 5],
    'article with a space' => ['AB 12 3', 'AB 12', 3],
    'no quantity' => ['AB-1', 'AB-1', null],
    'digits only' => ['100500', '100500', null],
    'zero' => ['AB-1 0', 'AB-1', 0],
    'byte order mark' => ["\u{FEFF}AB-1 2", 'AB-1', 2],
    'huge' => ['AB-1 999999999999999999999', 'AB-1', 1000000],
]);

it('skips empty lines and adds up repeats without regard to case (QO-04)', function (): void {
    $parser = app(QuickOrderParser::class);
    $rows = $parser->text("ab-1 2\r\n\r\n  \nAB-1\nКр-7;3\nкр-7 1");

    expect(array_column($rows, 'sku'))->toBe(['ab-1', 'Кр-7'])
        ->and(array_column($rows, 'qty'))->toBe([3, 4])
        ->and($parser->lineCount("a\n\nb\n"))->toBe(2)
        ->and($parser->line('   ;, '))->toBeNull();
});

it('refuses more lines than the setting and an empty field (QO-02)', function (): void {
    quickOrderOn(['quick_order_max_lines' => 3]);
    quickCustomer();

    quickParsed("a\nb\nc\nd")->assertHasErrors('list')->assertSet('rows', []);
    quickParsed("  \n ")->assertHasErrors('list');
    quickParsed("a\nb\nc")->assertHasNoErrors();
});
