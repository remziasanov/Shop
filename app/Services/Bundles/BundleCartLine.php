<?php

declare(strict_types=1);

namespace App\Services\Bundles;

/**
 * What a bundle row of the cart or checkout carries besides the ordinary figures (BN-20, BN-22, BN-27).
 */
final readonly class BundleCartLine
{
    /**
     * @param  list<BundlePart>  $parts
     * @param  list<int>  $prices  the viewer's price of one piece per part, kopecks
     */
    public function __construct(
        public array $parts,
        public array $prices,
        public int $sum,
        public ?int $cost,
    ) {}

    /**
     * «Турка × 1, Кофе 250 г × 2» (BN-27).
     */
    public function text(): string
    {
        return implode(', ', array_map(fn (BundlePart $part): string => __('bundles.part_line', ['name' => $part->name(), 'qty' => $part->qty]), $this->parts));
    }

    /**
     * BN-21: the «old price» of a bundle that is cheaper than its parts, when such a bundle counts as discounted.
     */
    public function oldPrice(int $unitPrice, bool $countsAsDiscounted): ?int
    {
        return $countsAsDiscounted && $this->sum > $unitPrice ? $this->sum : null;
    }
}
