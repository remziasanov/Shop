<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An article match without regard to case on both databases. MySQL: the collation of the column does that and the plain
 * `IN` uses the index. SQLite (tests): compares lower-cased; its `lower()` knows ASCII only, so the exact spelling is
 * kept beside it.
 */
final class SkuMatch
{
    /**
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  list<string>  $skus
     * @return TQuery
     */
    public static function whereIn(Builder $query, string $column, array $skus): Builder
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $query->whereIn($column, $skus);

            return $query;
        }

        $query->where(function (Builder $either) use ($column, $skus): void {
            $either->whereIn($column, $skus)
                ->orWhereIn(DB::raw('lower('.$column.')'), array_map(mb_strtolower(...), $skus));
        });

        return $query;
    }
}
