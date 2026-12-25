<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AuditAction;
use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Enums\ProductKind;
use App\Models\Product;
use App\Models\User;
use App\Services\Home\HomePageRenderer;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Users\AuditLogger;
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
    /** Bundles of one request: each is repriced at once, about 2 s for this many. */
    public const LIMIT = 200;

    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleAggregator $aggregator,
        private readonly PermissionService $permissions,
        private readonly PriceChangeContext $context,
        private readonly AuditLogger $audit,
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

        // The price history names who did it (BN-18).
        $changed = $this->context->run(PriceChangeSource::Bundle, null, function () use ($ids, $percent, $actor): array {
            $changed = DB::transaction(function () use ($ids, $percent, $actor): array {
                // Bundles in the trash are left alone.
                $bundles = Product::query()->whereIn('id', $ids)->where('kind', ProductKind::Bundle->value)
                    ->where('bundle_price_mode', BundlePriceMode::Percent->value)->orderBy('id')->lockForUpdate()->get();

                foreach ($bundles as $bundle) {
                    $bundle->forceFill(['bundle_discount' => bcadd($percent, '0', 2)])->save();
                }

                if ($bundles->isNotEmpty()) {
                    $this->audit->record(AuditAction::BundleDiscountSet, $actor, data: ['percent' => bcadd($percent, '0', 2), 'count' => $bundles->count()]);
                }

                return $bundles->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            });

            $this->aggregator->refresh($changed);

            return $changed;
        }, (int) $actor->getKey());

        HomePageRenderer::forget();

        return ['changed' => count($changed), 'skipped' => count($ids) - count($changed)];
    }
}
