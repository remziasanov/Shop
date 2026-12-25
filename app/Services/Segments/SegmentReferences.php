<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\SegmentConditionType;
use App\Exceptions\SegmentException;
use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\CustomerSegment;
use App\Models\Product;

/**
 * SG-03: a condition that names a deleted category, group or product makes the segment «needs fixing»; such a segment is
 * not built. The existing ids of many segments are read with three queries.
 */
final class SegmentReferences
{
    private const TYPES = [SegmentConditionType::Group, SegmentConditionType::BoughtCategory, SegmentConditionType::BoughtProduct];

    /** @var array<string, array<int, bool>> type => id => exists */
    private array $known = [];

    /**
     * @param  iterable<CustomerSegment>  $segments
     */
    public function preload(iterable $segments): void
    {
        $wanted = [];

        foreach ($segments as $segment) {
            $conditions = $this->parse($segment);

            foreach ($conditions === null ? [] : self::TYPES as $type) {
                $wanted[$type->value] = [...($wanted[$type->value] ?? []), ...$conditions->ids($type)];
            }
        }

        foreach ($wanted as $type => $ids) {
            $this->load(SegmentConditionType::from($type), $ids);
        }
    }

    public function needsFix(CustomerSegment $segment): bool
    {
        $conditions = $this->parse($segment);

        return $conditions === null || $this->broken($conditions);
    }

    public function broken(SegmentConditions $conditions): bool
    {
        foreach (self::TYPES as $type) {
            $ids = $conditions->ids($type);
            $this->load($type, $ids);

            foreach ($ids as $id) {
                if (! $this->known[$type->value][$id]) {
                    return true;
                }
            }
        }

        return false;
    }

    public function forget(): void
    {
        $this->known = [];
    }

    private function parse(CustomerSegment $segment): ?SegmentConditions
    {
        try {
            return SegmentConditions::fromArray($segment->conditions);
        } catch (SegmentException) {
            return null;
        }
    }

    /**
     * @param  list<int>  $ids
     */
    private function load(SegmentConditionType $type, array $ids): void
    {
        $missing = array_values(array_filter(array_unique($ids), fn (int $id): bool => ! isset($this->known[$type->value][$id])));

        if ($missing === []) {
            return;
        }

        $query = match ($type) {
            SegmentConditionType::Group => CustomerGroup::query(),
            SegmentConditionType::BoughtCategory => Category::query(),
            default => Product::query(),
        };
        $found = array_flip($query->whereKey($missing)->pluck('id')->all());

        foreach ($missing as $id) {
            $this->known[$type->value][$id] = isset($found[$id]);
        }
    }
}
