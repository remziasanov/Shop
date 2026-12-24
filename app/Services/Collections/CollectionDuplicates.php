<?php

declare(strict_types=1);

namespace App\Services\Collections;

/**
 * CL-20: pure functions over rules that tell when a collection lists exactly the products of another page.
 */
final class CollectionDuplicates
{
    /** The category whose page lists the same products: the only condition is one category (CL-20 а). */
    public function categoryOnly(CollectionRules $rules): ?int
    {
        $data = $rules->toArray();

        return array_keys($data) === ['categories'] && count($data['categories']) === 1 ? $data['categories'][0] : null;
    }

    /**
     * The filter page «category + one value of one characteristic» the rules describe (CL-20 б). Whether that
     * characteristic is indexed by single value is the caller's to check.
     *
     * @return array{category_id: int, attribute_id: int, value_id: int}|null
     */
    public function filterPage(CollectionRules $rules): ?array
    {
        $data = $rules->toArray();

        if (array_keys($data) !== ['categories', 'attributes'] || count($data['categories']) !== 1
            || count($data['attributes']) !== 1 || count($data['attributes'][0]['value_ids']) !== 1) {
            return null;
        }

        return [
            'category_id' => $data['categories'][0],
            'attribute_id' => $data['attributes'][0]['attribute_id'],
            'value_id' => $data['attributes'][0]['value_ids'][0],
        ];
    }

    /** Two collections with the same signature have the same conditions (CL-20 в), whatever the order of values. */
    public function signature(CollectionRules $rules): string
    {
        $data = $rules->toArray();

        foreach (['categories', 'brands', 'flags'] as $key) {
            if (isset($data[$key])) {
                sort($data[$key]);
            }
        }

        if (isset($data['attributes'])) {
            $attributes = array_map(function (array $item): array {
                sort($item['value_ids']);

                return $item;
            }, $data['attributes']);
            usort($attributes, fn (array $a, array $b): int => [$a['attribute_id'], $a['value_ids']] <=> [$b['attribute_id'], $b['value_ids']]);
            $data['attributes'] = $attributes;
        }

        ksort($data);

        return sha1((string) json_encode($data));
    }
}
