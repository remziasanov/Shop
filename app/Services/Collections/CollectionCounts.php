<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CatalogVersion;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * Numbers of products per collection and group (CL-08), cached for an hour and by catalog version. The missing numbers
 * of a list are computed together: one `UNION ALL` query per {@see CHUNK} collections, every branch a plain
 * `SELECT <id>, COUNT(*)` (no CTE, MySQL 5.7 and SQLite).
 */
final class CollectionCounts
{
    public const CHUNK = 100;

    public const TTL = 3600;

    public function __construct(private readonly CollectionFilters $filters) {}

    public function key(int $collectionId, AccessSet $access): string
    {
        return 'collection:count:'.$collectionId.':'.$access->cacheKey().':'.CatalogVersion::current();
    }

    /**
     * @param  iterable<Collection>  $collections
     * @return array<int, int> collection id => products of the group
     */
    public function for(iterable $collections, AccessSet $access): array
    {
        $counts = [];
        $missing = [];

        foreach ($collections as $collection) {
            $cached = Cache::get($this->key($collection->id, $access));

            if ($cached === null) {
                $missing[$collection->id] = $collection;
            } else {
                $counts[$collection->id] = (int) $cached;
            }
        }

        foreach (array_chunk($missing, self::CHUNK) as $chunk) {
            $union = $this->branch($chunk[0], $access);

            foreach (array_slice($chunk, 1) as $collection) {
                $union->unionAll($this->branch($collection, $access));
            }

            foreach ($union->get() as $row) {
                $this->put((int) $row->collection_id, $access, (int) $row->products_count);
                $counts[(int) $row->collection_id] = (int) $row->products_count;
            }
        }

        return $counts;
    }

    public function put(int $collectionId, AccessSet $access, int $count): void
    {
        Cache::put($this->key($collectionId, $access), $count, self::TTL);
    }

    /** Like {@see put()}, but writes only when nothing is cached, so a page view costs no file write. */
    public function add(int $collectionId, AccessSet $access, int $count): void
    {
        Cache::add($this->key($collectionId, $access), $count, self::TTL);
    }

    private function branch(Collection $collection, AccessSet $access): QueryBuilder
    {
        $query = Product::query()->visibleTo($access);
        $this->filters->for($collection, $access)->apply($query);

        return $query->toBase()->selectRaw((int) $collection->id.' as collection_id, count(*) as products_count');
    }
}
