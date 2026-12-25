<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Product;
use App\Models\User;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * WD-08: «Задать вес и габариты» for many products; needs `products.bulk`. Only the given values are written.
 */
final class MeasureWriter
{
    public const CHUNK = 500;

    public const FIELDS = ['weight_g', 'length_mm', 'width_mm', 'height_mm'];

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly DeliveryFeatures $features,
    ) {}

    /**
     * @param  list<int>  $productIds  up to CHUNK ids
     * @param  array<string, int>  $values  column => grams or millimetres
     * @return int number of products changed
     *
     * @throws AuthorizationException
     */
    public function write(array $productIds, array $values, User $actor): int
    {
        if (! $this->features->dimensions() || ! $this->permissions->allows($actor, 'products.bulk')) {
            throw new AuthorizationException;
        }

        $values = array_filter(
            array_intersect_key($values, array_flip(self::FIELDS)),
            fn (int $value): bool => $value > 0,
        );

        if ($values === []) {
            return 0;
        }

        $changed = 0;

        foreach (Product::query()->whereKey(array_slice($productIds, 0, self::CHUNK))->get() as $product) {
            $product->fill($values);

            if ($product->isDirty()) {
                $product->save();
                $changed++;
            }
        }

        return $changed;
    }
}
