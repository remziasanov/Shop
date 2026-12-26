<?php

declare(strict_types=1);

namespace App\Services\Orders;

/**
 * The composition of a bundle line in an editor plan (BN-40, BN-41).
 */
final class PlannedBundle
{
    /** @var list<int> BN-33: the share of the line total per component, kopecks */
    public array $amounts = [];

    /**
     * @param  list<PlannedComponent>  $components
     */
    public function __construct(
        public readonly array $components,
        /** BN-22: purchase price of one bundle, null when any part has none. */
        public readonly ?int $cost,
        /** BN-20: the sum of the parts for the group of the order, null when a part is gone. */
        public readonly ?int $sum,
        /** The composition version read for an added line, checked again under the lock (BN-34). */
        public readonly ?int $version = null,
        /** BN-66: the canonical choice of an added line with choosable rows, empty otherwise. */
        public readonly string $choice = '',
    ) {}

    /**
     * «Турка × 1, Кофе 250 г × 2» per one bundle (BN-27, BN-41).
     */
    public function text(int $bundles = 1): string
    {
        return implode(', ', array_map(
            fn (PlannedComponent $part): string => __('bundles.part_line', ['name' => $part->displayName(), 'qty' => $part->unitQty * $bundles]),
            $this->components,
        ));
    }
}
