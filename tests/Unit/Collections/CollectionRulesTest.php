<?php

declare(strict_types=1);

use App\Services\Collections\CollectionDuplicates;
use App\Services\Collections\CollectionRules;

it('keeps only the known keys and valid values of the rules (CL-04)', function (): void {
    $rules = CollectionRules::fromArray([
        'categories' => ['3', 3, -1, 'x', 5], 'brands' => ['A', '', 'A', 7], 'flags' => ['hit', 'sale', 'nope'],
        'attributes' => [['attribute_id' => 2, 'value_ids' => [1, 'a', 1]], ['value_ids' => [1]], 'bad'],
        'price_from' => '100', 'price_to' => 5.5, 'discounted' => 'yes', 'in_stock' => true, 'new_days' => 900, 'or' => [1],
    ]);

    expect($rules->toArray())->toBe([
        'categories' => [3, 5], 'brands' => ['A'], 'attributes' => [['attribute_id' => 2, 'value_ids' => [1]]],
        'price_from' => 100, 'flags' => ['hit'], 'in_stock' => true,
    ]);
});

it('applies the limits of every condition (CL-04)', function (): void {
    $rules = CollectionRules::fromArray([
        'categories' => range(1, 40), 'brands' => array_map(fn (int $i): string => 'b'.$i, range(1, 60)),
        'attributes' => array_map(fn (int $i): array => ['attribute_id' => $i, 'value_ids' => range(1, 30)], range(1, 5)),
    ]);

    expect($rules->categories)->toHaveCount(20)
        ->and($rules->brands)->toHaveCount(50)
        ->and($rules->attributes)->toHaveCount(3)
        ->and($rules->attributes[0]['value_ids'])->toHaveCount(20);
});

it('keeps a condition that lost every value and counts it as a condition, so it cannot mean «all products» (CL-04)', function (): void {
    $rules = CollectionRules::fromArray(['categories' => []]);

    expect($rules->categories)->toBe([])
        ->and($rules->toArray())->toBe(['categories' => []])
        ->and($rules->isSufficient())->toBeTrue();
});

it('does not accept «all products» or «only in stock» as a collection (CL-04)', function (): void {
    expect(CollectionRules::fromArray([])->isSufficient())->toBeFalse()
        ->and(CollectionRules::fromArray(['in_stock' => true])->isSufficient())->toBeFalse()
        ->and(CollectionRules::fromArray(['new_days' => 7])->isSufficient())->toBeTrue();
});

it('reads rubles of the form as kopecks and writes them back (CL-27)', function (): void {
    $rules = CollectionRules::fromForm(['rule_price_from' => '1 000,50', 'rule_price_to' => '3000', 'rule_categories' => [], 'rule_brands' => []]);

    expect($rules->priceFrom)->toBe(100050)
        ->and($rules->priceTo)->toBe(300000)
        ->and($rules->categories)->toBeNull()
        ->and($rules->toForm()['rule_price_from'])->toBe('1000.50')
        ->and($rules->toForm()['rule_price_to'])->toBe('3000');
});

it('finds the category and the filter page a collection repeats (CL-20)', function (): void {
    $duplicates = new CollectionDuplicates;
    $value = ['attribute_id' => 4, 'value_ids' => [9]];

    expect($duplicates->categoryOnly(CollectionRules::fromArray(['categories' => [2]])))->toBe(2)
        ->and($duplicates->categoryOnly(CollectionRules::fromArray(['categories' => [2, 3]])))->toBeNull()
        ->and($duplicates->categoryOnly(CollectionRules::fromArray(['categories' => [2], 'in_stock' => true])))->toBeNull()
        ->and($duplicates->filterPage(CollectionRules::fromArray(['categories' => [2], 'attributes' => [$value]])))->toBe(['category_id' => 2, 'attribute_id' => 4, 'value_id' => 9])
        ->and($duplicates->filterPage(CollectionRules::fromArray(['categories' => [2], 'attributes' => [['attribute_id' => 4, 'value_ids' => [9, 10]]]])))->toBeNull()
        ->and($duplicates->filterPage(CollectionRules::fromArray(['categories' => [2], 'attributes' => [$value], 'flags' => ['hit']])))->toBeNull();
});

it('gives the same signature to the same conditions in any order (CL-20)', function (): void {
    $duplicates = new CollectionDuplicates;
    $a = CollectionRules::fromArray(['categories' => [1, 2], 'brands' => ['x', 'y'], 'attributes' => [['attribute_id' => 1, 'value_ids' => [2, 3]]]]);
    $b = CollectionRules::fromArray(['attributes' => [['attribute_id' => 1, 'value_ids' => [3, 2]]], 'brands' => ['y', 'x'], 'categories' => [2, 1]]);
    $c = CollectionRules::fromArray(['categories' => [1]]);

    expect($duplicates->signature($a))->toBe($duplicates->signature($b))
        ->and($duplicates->signature($a))->not->toBe($duplicates->signature($c));
});
