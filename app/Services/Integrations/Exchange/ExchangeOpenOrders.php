<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Models\ExchangeRun;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\IntegrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * IX-11, the source setting `stock_minus_open`: what the shop has taken from stock for requests the accounting program
 * does not know yet: those an order export has still to carry, and those made (picked up, for a reservation) after the
 * time of the file that no export holds. With the export off or never succeeded, only the time counts.
 */
final class ExchangeOpenOrders
{
    private const BATCH = 500;

    /** The position of the API counts only while its receiver is alive: a one-off call stops counting after this. */
    private const API_POSITION_DAYS = 7;

    public function applies(Import $import): bool
    {
        return (bool) ($import->analysis['exchange']['minus_open'] ?? false);
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, int> by lower-cased article; articles without open orders are absent
     */
    public function quantities(Import $import, array $skus): array
    {
        if ($skus === [] || ! $this->applies($import)) {
            return [];
        }

        $found = [];
        $byExport = $this->byExport();

        foreach (array_chunk(array_values(array_unique($skus)), self::BATCH) as $chunk) {
            $products = [];
            $variants = [];

            foreach (Product::query()->whereIn('sku', $chunk)->get(['id', 'sku']) as $product) {
                $products[$product->id] = mb_strtolower($product->sku, 'UTF-8');
            }

            foreach (ProductVariant::query()->whereIn('sku', $chunk)->get(['id', 'sku']) as $variant) {
                $variants[$variant->id] = mb_strtolower($variant->sku, 'UTF-8');
            }

            foreach ([['variant_id', $variants], ['product_id', $products]] as [$column, $names]) {
                if ($names === []) {
                    continue;
                }

                $ids = array_keys($names);
                $rows = [
                    ...$this->ordered('order_items', $column, $ids, $import, $byExport),
                    ...$this->ordered('order_item_components', $column, $ids, $import, $byExport),
                    ...$this->pickedUp($column, $ids, $import, $byExport),
                ];

                foreach ($rows as $row) {
                    $sku = $names[(int) $row->unit];
                    $found[$sku] = ($found[$sku] ?? 0) + (int) $row->total;
                }
            }
        }

        return $found;
    }

    /**
     * What orders hold: they take from `stock_qty` when they are made. A reservation is left out: while it is held,
     * `reserved_qty` already covers it.
     *
     * @param  list<int>  $ids
     * @return Collection<int, \stdClass>
     */
    private function ordered(string $table, string $column, array $ids, Import $import, bool $byExport): Collection
    {
        $query = DB::table($table.' as line')->where('line.stock_applied_qty', '>', 0);

        if ($table === 'order_item_components') {
            $query->join('order_items as item', 'item.id', '=', 'line.order_item_id')->join('orders', 'orders.id', '=', 'item.order_id');
        } else {
            $query->join('orders', 'orders.id', '=', 'line.order_id');
        }

        $query->where('orders.type', '!=', OrderType::Reservation->value)
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::Expired->value]);

        return $this->unknown($query, $import, $byExport, 'orders.created_at')
            ->whereIn('line.'.$column, $ids)
            ->when($column === 'product_id', fn (Builder $query) => $query->whereNull('line.variant_id'))
            ->groupBy('line.'.$column)
            ->selectRaw('line.'.$column.' as unit, sum(line.stock_applied_qty) as total')
            ->get();
    }

    /**
     * What picked up reservations took from `stock_qty`, from the stock journal: completion resets the quantity of the
     * lines. The time that counts is that of the pick-up, not of the reservation.
     *
     * @param  list<int>  $ids
     * @return Collection<int, \stdClass>
     */
    private function pickedUp(string $column, array $ids, Import $import, bool $byExport): Collection
    {
        $query = DB::table('stock_movements as movement')
            ->join('orders', 'orders.id', '=', 'movement.source_id')
            ->where('movement.reason', StockMovementReason::ReservationCompleted->value)
            ->where('movement.source_type', StockDocumentType::Order->value);

        return $this->unknown($query, $import, $byExport, 'movement.created_at')
            ->whereIn('movement.'.$column, $ids)
            ->when($column === 'product_id', fn (Builder $query) => $query->where('movement.is_variant_row', false))
            ->groupBy('movement.'.$column)
            ->selectRaw('movement.'.$column.' as unit, -sum(movement.stock_delta) as total')
            ->get();
    }

    /**
     * Only what the accounting program does not know. With the export on, a marked request is known. An unmarked one is
     * unknown while the export will still carry it ({@see carriedLater()}); otherwise the export never brings it, and the
     * file time counts, as with the export off.
     */
    private function unknown(Builder $query, Import $import, bool $byExport, string $takenAt): Builder
    {
        $query->whereNull('orders.deleted_at');
        $since = CarbonImmutable::parse((string) ($import->analysis['exchange']['file_time'] ?? $import->created_at))
            ->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        if (! $byExport) {
            return $query->where($takenAt, '>', $since);
        }

        return $query->whereNull('orders.exchange_exported_at')->where(fn (Builder $unknown) => $unknown
            ->where($takenAt, '>', $since)
            ->orWhere(fn (Builder $pending) => $this->carriedLater($pending)));
    }

    /**
     * The export will still select the request: its kind is exported, and it is either in a status that can still change
     * (the change moves it past the position, whether that status is exported now or only after the change), or in a
     * final exported status after the position. A final request the position has passed by, or in a final status that is
     * not exported, is never selected. The position is the lesser of those that count: that of the shop
     * (`exchange_orders_cursor`) whenever set, that of the API (`exchange_orders_api_cursor`) only while it has moved
     * within the last {@see API_POSITION_DAYS} days.
     */
    private function carriedLater(Builder $query): void
    {
        $settings = app(IntegrationSettings::class);
        $statuses = $settings->exchange_orders_statuses;
        $readAt = $settings->exchange_orders_api_read_at;
        $apiCounts = $readAt !== null && CarbonImmutable::parse($readAt)->greaterThanOrEqualTo(now()->subDays(self::API_POSITION_DAYS));
        $positions = array_values(array_filter([$settings->exchange_orders_cursor, $apiCounts ? $settings->exchange_orders_api_cursor : null]));
        $cursor = $positions === [] ? null : min($positions);
        $final = array_values(array_map(
            static fn (OrderStatus $status): string => $status->value,
            array_filter(OrderStatus::cases(), static fn (OrderStatus $status): bool => $status->isFinal()),
        ));

        $query->whereIn('orders.type', $settings->exchange_orders_types)->where(fn (Builder $status) => $status
            ->whereNotIn('orders.status', $final)
            ->orWhere(fn (Builder $exported) => $exported->whereIn('orders.status', $statuses)->when(
                $cursor !== null,
                fn (Builder $query) => $query->where(fn (Builder $next) => ExchangeOrdersSelection::after($next, $cursor)),
            )));
    }

    /**
     * The export marks tell what the accounting program knows only once an export has succeeded; before that the whole
     * history would look unknown to it.
     */
    private function byExport(): bool
    {
        $settings = app(IntegrationSettings::class);

        return $settings->exchange_orders_enabled && ($settings->exchange_orders_cursor !== null
            || ExchangeRun::query()->where('direction', ExchangeDirection::Out->value)->where('state', ExchangeRunState::Done->value)->exists());
    }
}
