<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/payments.php';

/*
 * RT-04, RT-08: the lines of a return are written in multi-row statements, so a long draft and its posting cost a few
 * queries, not one per line. Stock is still written by StockService, one unit at a time.
 */

beforeEach(fn () => returnsOn());

it('writes the lines of a draft and of a posting in batches (RT-04, RT-08)', function (): void {
    $admin = returnAdmin();
    $count = 60;
    $order = soldOrder(array_map(fn (): array => [sellable(['stock_qty' => 0]), 1, '10.00'], range(1, $count)));
    $measure = function (Closure $work): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $work();
        DB::disableQueryLog();

        return [$result, array_column(DB::getQueryLog(), 'query')];
    };
    $onLines = fn (array $queries): int => count(array_filter($queries, fn (string $sql): bool => preg_match('/^(insert into|update) .order_return_items./', $sql) === 1));

    [$draft, $saving] = $measure(fn () => draftReturn($order, array_fill(0, $count, 1), user: $admin));
    [$posted, $posting] = $measure(fn () => postReturn($draft, $admin));

    // Without batches: more than 60 and 180 queries.
    expect($onLines($saving))->toBe(1)
        ->and(count($saving))->toBeLessThanOrEqual(20)
        ->and($onLines($posting))->toBe(1)
        ->and(count($posting))->toBeLessThanOrEqual($count + 40)
        ->and($posted->items()->where('restocked_qty', 1)->count())->toBe($count)
        ->and($posted->items()->where('amount', '10.00')->where('calc_amount', '10.00')->count())->toBe($count);
});
