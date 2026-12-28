<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\BundleChoiceMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BN-07: in which bundles a product or a variant takes part. Asked before destructive changes of a component. Nothing
 * is queried while no bundle was ever saved.
 */
final class BundleGuard
{
    public function __construct(private readonly BundleFeatures $features) {}

    /**
     * Names with articles of the bundles that use any of the products.
     *
     * @param  list<int>  $productIds
     * @return list<string>
     */
    public function bundlesOfProducts(array $productIds, bool $onlyWithoutVariant = false): array
    {
        return $this->names(function ($query) use ($productIds, $onlyWithoutVariant): void {
            $query->whereIn('bi.product_id', $productIds);

            if ($onlyWithoutVariant) {
                // A choosable row names the card, not the whole product as a unit.
                $query->whereNull('bi.variant_id')->where('bi.choice', BundleChoiceMode::None->value);
            }
        }, $productIds);
    }

    /**
     * @param  list<int>  $variantIds
     * @param  int|null  $choiceCard  also the bundles whose choosable row is this card (BN-59)
     * @return list<string>
     */
    public function bundlesOfVariants(array $variantIds, ?int $choiceCard = null): array
    {
        return $this->names(function ($query) use ($variantIds, $choiceCard): void {
            $query->where(function ($any) use ($variantIds, $choiceCard): void {
                $any->whereIn('bi.variant_id', $variantIds);

                if ($choiceCard !== null) {
                    $any->orWhere(fn ($open) => $open->where('bi.product_id', $choiceCard)->where('bi.choice', '!=', BundleChoiceMode::None->value));
                }
            });
        }, $choiceCard === null ? $variantIds : [$choiceCard, ...$variantIds]);
    }

    /**
     * BN-59: the bundles with a choosable row of this card that has no allowed variant left; asked after a variant was
     * switched off or deleted.
     *
     * @return list<string>
     */
    public function bundlesWithoutChoice(int $productId): array
    {
        return $this->names(function ($query) use ($productId): void {
            $query->where('bi.product_id', $productId)->where('bi.choice', '!=', BundleChoiceMode::None->value)
                ->whereNotExists(fn ($other) => $other->from('product_variants as o')
                    ->whereColumn('o.product_id', 'bi.product_id')->where('o.is_active', true)->whereNull('o.deleted_at')
                    ->where(fn ($allowed) => $allowed->where('bi.choice', BundleChoiceMode::Any->value)
                        ->orWhereExists(fn ($entry) => $entry->from('bundle_item_variants as e')->whereColumn('e.bundle_item_id', 'bi.id')->whereColumn('e.variant_id', 'o.id'))));
        }, [$productId]);
    }

    /**
     * «Name (ART)» joined for a message.
     *
     * @param  list<string>  $names
     */
    public static function text(array $names): string
    {
        return implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ' …' : '');
    }

    /**
     * @param  callable(Builder): void  $constrain
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function names(callable $constrain, array $ids): array
    {
        if ($ids === [] || ! $this->features->used()) {
            return [];
        }

        $query = DB::table('bundle_items as bi')->join('products as b', 'b.id', '=', 'bi.bundle_id');
        $constrain($query);

        return $query->orderBy('b.id')->distinct()->limit(20)->get(['b.id', 'b.name', 'b.sku'])
            ->map(fn (object $row): string => $row->name.' ('.$row->sku.')')
            ->all();
    }
}
