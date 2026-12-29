<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Models\Product;
use App\Models\ProductVariant;
use DateTimeInterface;
use Illuminate\Http\Request;

/**
 * API-07: the stock figures of the units. They are catalog data, whatever the stock tracking switch of the shop says.
 */
final class ApiStockReader
{
    public function __construct(private readonly ApiUnitReader $units) {}

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function read(Request $request): array
    {
        $read = $this->units->read($request, false);

        return [
            'items' => array_map(fn (Product|ProductVariant $unit): array => [
                'sku' => $unit->sku,
                'stock' => $unit->stock_qty,
                'reserved' => (int) $unit->reserved_qty,
                'available' => $unit->stock_qty === null ? null : max($unit->stock_qty - (int) $unit->reserved_qty, 0),
                'tracked' => $unit->stock_qty !== null,
                'updated_at' => $unit->updated_at?->format(DateTimeInterface::ATOM),
            ], $read['units']),
            'next_cursor' => $read['next_cursor'],
        ];
    }
}
