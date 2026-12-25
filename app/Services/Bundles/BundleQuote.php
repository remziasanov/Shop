<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleIssue;
use App\Models\Product;

/**
 * BN-11: how many bundles can be assembled right now, or why none.
 */
final readonly class BundleQuote
{
    /**
     * @param  int|null  $qty  number of bundles, null when nothing limits them (not tracked); 0 with an issue
     * @param  BundlePart|null  $limiting  the component that limits the number
     * @param  list<BundlePart>  $parts
     */
    public function __construct(
        public Product $bundle,
        public ?BundleIssue $issue,
        public ?int $qty,
        public ?BundlePart $limiting,
        public array $parts,
    ) {}
}
