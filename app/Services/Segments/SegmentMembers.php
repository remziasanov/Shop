<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Models\Customer;
use App\Models\CustomerSegment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the current build of segments. Readers never see a build in progress.
 */
final class SegmentMembers
{
    /**
     * One query by the primary key of the members (SG-10).
     */
    public function contains(int $segmentId, int $customerId): bool
    {
        return $this->current(DB::table('customer_segment_members'))
            ->where('customer_segment_members.segment_id', $segmentId)
            ->where('customer_segment_members.customer_id', $customerId)
            ->exists();
    }

    /**
     * Narrows a query of customers to the members of the current build.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function constrain(Builder $query, int $segmentId): Builder
    {
        return $query->whereExists(fn (QueryBuilder $members) => $this->current($members->selectRaw('1')->from('customer_segment_members'))
            ->where('customer_segment_members.segment_id', $segmentId)
            ->whereColumn('customer_segment_members.customer_id', 'customers.id'));
    }

    /**
     * Members who are still allowed in a segment: a customer blocked or leaving after the build is left out.
     *
     * @return Builder<Customer>
     */
    public function query(int $segmentId): Builder
    {
        return $this->constrain(SegmentQuery::eligible(Customer::query()), $segmentId);
    }

    /**
     * @return Collection<int, string> segment id => name
     */
    public function namesOf(int $customerId): Collection
    {
        return $this->current(DB::table('customer_segment_members'))
            ->where('customer_segment_members.customer_id', $customerId)
            ->orderBy('customer_segments.name')
            ->pluck('customer_segments.name', 'customer_segments.id');
    }

    /**
     * @return array<int, string> all segments, for filters
     */
    public function options(): array
    {
        return CustomerSegment::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    private function current(QueryBuilder $query): QueryBuilder
    {
        return $query->join('customer_segments', fn (JoinClause $join) => $join
            ->on('customer_segments.id', '=', 'customer_segment_members.segment_id')
            ->on('customer_segments.build_no', '=', 'customer_segment_members.build_no'));
    }
}
