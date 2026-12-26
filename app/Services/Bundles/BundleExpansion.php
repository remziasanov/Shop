<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Models\BundleItem;

/**
 * BN-34: the compositions read before the checkout transaction, to know what to lock, and their versions, to notice a
 * change under the lock.
 */
final readonly class BundleExpansion
{
    /**
     * @param  array<int, list<BundleItem>>  $rows  by bundle id
     * @param  array<int, int>  $versions  composition version by bundle id
     */
    public function __construct(
        public array $rows = [],
        public array $versions = [],
    ) {}

    /**
     * @return list<int> products of the components
     */
    public function productIds(): array
    {
        return array_values(array_unique(array_map(fn (BundleItem $row): int => $row->product_id, $this->all())));
    }

    /**
     * @return list<int> variants of the components
     */
    public function variantIds(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (BundleItem $row): ?int => $row->variant_id, $this->all()))));
    }

    /**
     * Whether a bundle contains this unit of stock (of a choosable row: any variant of its card).
     */
    public function contains(int $bundleId, int $productId, ?int $variantId): bool
    {
        foreach ($this->rows[$bundleId] ?? [] as $row) {
            if ($row->product_id === $productId && ($row->variant_id === $variantId || ($row->choice->isOpen() && $variantId !== null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the composition read earlier is still the one of the locked bundle row.
     */
    public function isCurrent(int $bundleId, int $version): bool
    {
        return ($this->versions[$bundleId] ?? null) === $version;
    }

    /**
     * @return list<BundleItem>
     */
    private function all(): array
    {
        return array_merge(...array_values($this->rows ?: [[]]));
    }
}
