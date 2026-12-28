<?php

declare(strict_types=1);

use App\Jobs\AssignOrderManagers;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\File;

/** Columns that are technical marks, not part of what a receiver sees: writing only them does not move updated_at. */
const ORDER_TECHNICAL_MARKS = ['review_request_sent_at', 'exchange_exported_at', 'credit_reminded_at', 'credit_overdue_notified_at', 'expiring_notified_at'];

it('moves updated_at when the managers are assigned in bulk (API-06)', function (): void {
    $this->travelTo('2027-01-01 10:00:00');
    $order = Order::factory()->create(['number' => 'Z-90001']);
    OrderStatusHistory::factory()->create(['order_id' => $order->id, 'user_id' => User::factory()->create()->id]);
    $this->travelTo('2027-01-02 10:00:00');

    AssignOrderManagers::dispatchSync();

    expect($order->fresh()->manager_id)->not->toBeNull()
        ->and($order->fresh()->updated_at->toDateTimeString())->toBe('2027-01-02 10:00:00');
});

it('moves updated_at on a manager change, a tracking number, a deletion and a restore (API-06)', function (): void {
    $this->travelTo('2027-01-01 10:00:00');
    $order = Order::factory()->create();

    foreach ([
        '2027-01-02' => fn () => $order->forceFill(['manager_id' => User::factory()->create()->id])->save(),
        '2027-01-03' => fn () => $order->forceFill(['tracking_number' => '123'])->save(),
        '2027-01-04' => fn () => $order->delete(),
        '2027-01-05' => fn () => $order->restore(),
        '2027-01-06' => fn () => Order::query()->whereKey($order->id)->update(['paid_amount' => '1.00']),
    ] as $day => $change) {
        $this->travelTo($day.' 10:00:00');
        $change();

        expect(Order::withTrashed()->findOrFail($order->id)->updated_at->toDateString())->toBe($day);
    }
});

it('writes orders through the query builder only with updated_at, except technical marks (API-06, architecture)', function (): void {
    $offenders = [];

    foreach (File::allFiles(app_path()) as $file) {
        $source = $file->getContents();

        // A statement that starts from the orders table (or drops to the base builder of the model) and writes.
        preg_match_all("/(?:DB::table\\('orders'[^;]*?|Order::[^;]*?->toBase\\(\\)[^;]*?)->(?:update|increment|decrement|upsert)\\([^;]*;/s", $source, $matches);

        foreach ($matches[0] as $statement) {
            if (str_contains($statement, "'updated_at'")) {
                continue;
            }

            preg_match_all('/->update\\(\\[(.*?)\\]\\)/s', $statement, $update);
            preg_match_all("/'([a-z_]+)' =>/", $update[1][0] ?? '', $keys);

            if ($keys[1] !== [] && array_diff($keys[1], ORDER_TECHNICAL_MARKS) === []) {
                continue;
            }

            $offenders[] = $file->getRelativePathname().': '.trim($statement);
        }
    }

    expect($offenders)->toBe([]);
});
