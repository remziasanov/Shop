<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Models\Product;
use App\Models\ProductVariant;
use DateTimeInterface;
use Illuminate\Http\Request;

/**
 * API-08: base price, old price (a variant without its own takes the card's) and the final price after the price rules.
 */
final class ApiPriceReader
{
    public function __construct(private readonly ApiUnitReader $units) {}

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function read(Request $request): array
    {
        $read = $this->units->read($request, true, ['base_price', 'compare_at_price']);

        return [
            'items' => array_map(function (Product|ProductVariant $unit): array {
                $card = $unit instanceof ProductVariant ? $unit->product : null;

                return [
                    'sku' => $unit->sku,
                    'price' => $unit->base_price ?? $card?->base_price,
                    'compare_at_price' => $unit->compare_at_price ?? $card?->compare_at_price,
                    'final_price' => $unit->final_price,
                    'updated_at' => $unit->updated_at?->format(DateTimeInterface::ATOM),
                ];
            }, $read['units']),
            'next_cursor' => $read['next_cursor'],
        ];
    }
}
