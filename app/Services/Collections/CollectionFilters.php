<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CategoryTree;
use App\Settings\SalesSettings;

/**
 * Builds the {@see CollectionFilter} of a collection for one access set.
 */
final class CollectionFilters
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly SalesSettings $sales,
    ) {}

    public function for(Collection $collection, AccessSet $access): CollectionFilter
    {
        return new CollectionFilter($collection, CollectionRules::fromArray($collection->rules), $access, $this->tree, $this->sales);
    }
}
