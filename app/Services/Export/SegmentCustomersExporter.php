<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Customer;
use App\Services\Segments\SegmentMembers;
use App\Services\Tags\TagFeatures;

/**
 * SG-09: the customers of a segment's current build as .xlsx, in chunks of 1000. Text cells that start like a formula get
 * an apostrophe. Customers who are blocked or leaving are not exported.
 */
final class SegmentCustomersExporter
{
    public const CHUNK = 1000;

    public function __construct(private readonly SegmentMembers $members) {}

    /**
     * @param  array<string, mixed>  $params  segment_id
     */
    public function count(array $params): int
    {
        return $this->members->query((int) ($params['segment_id'] ?? 0))->count();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;

        try {
            // AR-02: «Метки» only while tags are on.
            $tags = app(TagFeatures::class)->enabled();
            $book->sheet(__('segments.export.sheet'), [1 => 28, 2 => 32, 3 => 18, 4 => 18, 5 => 14, 6 => 10, 7 => 14, 8 => 14]);
            $book->header(array_map(
                fn (string $key): string => __('segments.export.columns.'.$key),
                ['name', 'email', 'phone', 'group', 'registered', 'orders', 'total', 'last_order', 'consent_email', 'consent_email_at', 'consent_telegram', 'consent_telegram_at', ...($tags ? ['tags'] : [])],
            ));

            $this->members->query((int) ($params['segment_id'] ?? 0))
                ->leftJoin('customer_groups', 'customer_groups.id', '=', 'customers.customer_group_id')
                ->leftJoin('customer_stats', 'customer_stats.customer_id', '=', 'customers.id')
                ->select([
                    'customers.id', 'customers.name', 'customers.email', 'customers.phone', 'customers.created_at',
                    'customers.marketing_email_at', 'customers.marketing_telegram_at', 'customer_groups.name as group_name',
                    'customer_stats.orders_count as stat_count', 'customer_stats.orders_total as stat_total', 'customer_stats.last_order_at as stat_last',
                ])
                ->when($tags, fn ($query) => $query->with('tags'))
                ->chunkById(self::CHUNK, function ($customers) use ($book, &$rows, $tags): void {
                    foreach ($customers as $customer) {
                        $book->row([...$this->row($customer, $book), ...($tags ? [CustomerOrdersExporter::safeText($customer->tags->pluck('name')->implode(', '))] : [])]);
                        $rows++;
                    }
                }, 'customers.id', 'id');
        } finally {
            $book->close();
        }

        return $rows;
    }

    /**
     * @return list<mixed>
     */
    private function row(Customer $customer, XlsxBook $book): array
    {
        $yes = __('segments.export.yes');
        $no = __('segments.export.no');
        $last = $customer->getAttribute('stat_last');

        return [
            CustomerOrdersExporter::safeText($customer->name),
            CustomerOrdersExporter::safeText($customer->email),
            CustomerOrdersExporter::safeText((string) $customer->phone),
            CustomerOrdersExporter::safeText((string) $customer->getAttribute('group_name')),
            $customer->created_at?->format('d.m.Y'),
            (int) $customer->getAttribute('stat_count'),
            $book->money((int) $customer->getAttribute('stat_total')),
            $last === null ? null : date('d.m.Y', (int) strtotime((string) $last)),
            $customer->marketing_email_at === null ? $no : $yes,
            $customer->marketing_email_at?->format('d.m.Y'),
            $customer->marketing_telegram_at === null ? $no : $yes,
            $customer->marketing_telegram_at?->format('d.m.Y'),
        ];
    }
}
