<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundlePriceMode;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Models\User;
use App\Services\Home\HomePageRenderer;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * BN-51: «Задать скидку комплекта, %» for the selected bundles of the «percent» mode. Writes the discount under lock;
 * the price follows after the commit (history source «bundle», BN-18).
 */
final class BundleBulkDiscount
{
    /** Bundles of one request: each is repriced at once. */
    public const LIMIT = 500;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAggregator $aggregator,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  list<int>  $ids  the selected products, whatever their kind
     * @return array{changed: int, skipped: int} skipped: selected rows that are not bundles of the «percent» mode
     *
     * @throws AuthorizationException when the actor lacks `prices.bulk`
     * @throws InvalidArgumentException a percent outside 0…99.99, or too many rows
     */
    public function apply(array $ids, string $percent, User $actor): array
    {
        if (! $this->permissions->allows($actor, 'prices.bulk')) {
            throw new AuthorizationException;
        }

        $percent = str_replace(',', '.', trim($percent));
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if (! $this->features->enabled() || count($ids) > self::LIMIT
            || preg_match('/^\d{1,2}(\.\d{1,2})?$/', $percent) !== 1) {
            throw new InvalidArgumentException('Invalid bundle discount request.');
        }

        $changed = DB::transaction(function () use ($ids, $percent): array {
            $bundles = Product::withTrashed()->whereIn('id', $ids)->where('kind', ProductKind::Bundle->value)
                ->where('bundle_price_mode', BundlePriceMode::Percent->value)->orderBy('id')->lockForUpdate()->get();

            foreach ($bundles as $bundle) {
                $bundle->forceFill(['bundle_discount' => bcadd($percent, '0', 2)])->save();
            }

            return $bundles->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        });

        $this->aggregator->refresh($changed);
        HomePageRenderer::forget();

        return ['changed' => count($changed), 'skipped' => count($ids) - count($changed)];
    }
}
