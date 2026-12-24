<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\AccessSet;
use App\Services\Catalog\CatalogVersion;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
        return $this->forWith($collections, $access)['counts'];
    }

    /**
     * {@see for()} that lets another small query travel with the first count query, so the caller saves a round trip
     * (the menu, NF-100). `extra` holds the rows of that query, or null when no numbers had to be counted and it was not
     * run.
     *
     * @param  iterable<Collection>  $collections
     * @param  QueryBuilder|null  $extra  selects exactly the columns named by `$columns`
     * @param  list<string>  $columns
     * @return array{counts: array<int, int>, extra: list<object>|null}
     */
    public function forWith(iterable $collections, AccessSet $access, ?QueryBuilder $extra = null, array $columns = []): array
    {
        $counts = [];
        $missing = [];
        $rows = null;

        foreach ($collections as $collection) {
            $cached = Cache::get($this->key($collection->id, $access));

            if ($cached === null) {
                $missing[$collection->id] = $collection;
            } else {
                $counts[$collection->id] = (int) $cached;
            }
        }

        foreach (array_chunk($missing, self::CHUNK) as $index => $chunk) {
            $with = $index === 0 && $extra !== null ? $columns : [];
            $union = $this->branch($chunk[0], $access, $with);

            foreach (array_slice($chunk, 1) as $collection) {
                $union->unionAll($this->branch($collection, $access, $with));
            }

            if ($with !== []) {
                $second = $extra->clone();
                $second->columns = [DB::raw('null as collection_id'), DB::raw('null as products_count'), ...($extra->columns ?? [])];
                $union->unionAll($second);
                $rows = [];
            }

            foreach ($union->get() as $row) {
                if ($row->collection_id === null) {
                    $rows[] = $row;

                    continue;
                }

                $this->put((int) $row->collection_id, $access, (int) $row->products_count);
                $counts[(int) $row->collection_id] = (int) $row->products_count;
            }
        }

        return ['counts' => $counts, 'extra' => $rows];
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

    /** @param  list<string>  $empty  columns of a piggybacked query, null in a count row */
    private function branch(Collection $collection, AccessSet $access, array $empty = []): QueryBuilder
    {
        $query = Product::query()->visibleTo($access);
        $this->filters->for($collection, $access)->apply($query);

        $select = (int) $collection->id.' as collection_id, count(*) as products_count';

        foreach ($empty as $column) {
            $select .= ', null as '.$column;
        }

        return $query->toBase()->selectRaw($select);
    }
}
