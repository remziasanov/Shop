<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Exceptions\BundleException;
use App\Models\BundleItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Home\HomePageRenderer;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * BN-04, BN-05: the only writer of `bundle_items`. The form, and later the import and the copy, pass the rows through
 * the same checks. One transaction which locks the bundle and the products of its new composition in one ascending
 * query (D-329) and raises the composition version; the caches are recomputed after the commit.
 */
final class BundleEditor
{
    public function __construct(
        private readonly BundleFeatures $features,
        private readonly BundleLoader $loader,
        private readonly BundlePricer $pricer,
        private readonly BundleAvailability $availability,
        private readonly AgeRestrictionResolver $age,
        private readonly PriceChangeContext $context,
        private readonly AuditLogger $audit,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  list<array{unit: string|null, qty: int|string|null}>  $rows  unit = «p:{product}» or «v:{variant}»
     * @param  User|null  $actor  null: a system action
     *
     * @throws BundleException
     * @throws AuthorizationException
     */
    public function save(Product $bundle, array $rows, BundlePriceMode $mode, ?string $discount, ?User $actor = null): void
    {
        if (! $this->features->enabled()) {
            throw BundleException::of('disabled');
        }

        if ($actor !== null && ! $this->permissions->allows($actor, $bundle->wasRecentlyCreated ? 'products.create' : 'products.update')) {
            throw new AuthorizationException;
        }

        $componentIds = $this->componentIds($rows);

        DB::transaction(function () use ($bundle, $rows, $componentIds, $mode, $discount, $actor): void {
            $locked = $this->lockProducts($bundle->id, $componentIds)->firstWhere('id', $bundle->id);

            if ($locked === null || $locked->trashed() || ! $locked->isBundle() || $locked->has_variants) {
                throw BundleException::of('not_bundle');
            }

            $wanted = $this->normalize($locked, $rows);
            $old = $this->loader->rows([$locked->id])[$locked->id] ?? [];
            $parts = $this->loader->parts([$locked->id], [$locked->id => $wanted])[$locked->id];
            $this->assertParts($locked, $parts);

            $sum = (int) $this->pricer->retailSum($parts);
            $discount = $this->discount($mode, $discount, $sum);
            $previousMode = $locked->bundle_price_mode;

            $was = $this->describe($old);
            $now = $this->describe($wanted, $parts);

            BundleItem::query()->where('bundle_id', $locked->id)->delete();

            foreach ($wanted as $row) {
                $row->save();
            }

            $locked->forceFill([
                'bundle_price_mode' => $mode,
                'bundle_discount' => $discount,
                'bundle_parts_price' => Money::toRubles($sum),
                'bundle_version' => $locked->bundle_version + 1,
            ]);
            $price = $this->pricer->calculate($mode, $discount, $sum);

            if ($price !== null) {
                $locked->base_price = Money::toRubles($price);
            }

            // The mark is a row of its own, written in this transaction: a bundle never exists without it.
            $this->features->markUsed();
            // The user of an outer context (an import, a bulk action) stays the author.
            $this->context->run($price === null ? $this->context->source() : PriceChangeSource::Bundle, $this->context->importId(), fn (): bool => $locked->save(), $this->context->userId());

            if ($was !== $now) {
                $this->audit->record(AuditAction::BundleCompositionChanged, $actor, $locked, ['sku' => $locked->sku, 'was' => $was, 'now' => $now, 'version' => $locked->bundle_version]);
            }

            if ($previousMode !== null && $previousMode !== $mode) {
                $this->audit->record(AuditAction::BundlePriceModeChanged, $actor, $locked, ['sku' => $locked->sku, 'was' => $previousMode->value, 'now' => $mode->value]);
            }

            $id = $locked->id;

            DB::afterCommit(function () use ($id): void {
                // The composition is saved: a failing cache refresh is reported, `shop:bundles` repeats it (R3).
                try {
                    app(BundleAggregator::class)->refresh([$id]);
                    HomePageRenderer::forget();
                } catch (Throwable $e) {
                    report($e);
                }
            });
        });

        $bundle->refresh();
        $bundle->unsetRelation('bundleItems');
    }

    /**
     * The checks of {@see save()} without writing anything (the dry run of the import, and a row that changes nothing).
     * `$complete` is false while some rows of the composition are not in the catalog yet: what depends on all of them
     * (empty, too few, the discount in rubles) is then left to the real save.
     *
     * @param  Product  $bundle  the card as it would be saved; a new one needs no id
     * @param  list<array{unit: string|null, qty: int|string|null}>  $rows
     *
     * @throws BundleException
     */
    public function check(Product $bundle, array $rows, bool $complete, BundlePriceMode $mode, ?string $discount): void
    {
        $id = (int) $bundle->id;
        $wanted = $this->normalize($bundle, $rows, $complete);

        if ($wanted === []) {
            return;
        }

        $parts = $this->loader->parts([$id], [$id => $wanted])[$id];
        $this->assertParts($bundle, $parts);

        if ($complete) {
            $this->discount($mode, $discount, (int) $this->pricer->retailSum($parts));
        }
    }

    /**
     * Takes the locks of a save ahead of it, for a caller that writes the bundle card in the same transaction first
     * (the product form). Must be the first locks of that transaction.
     *
     * @param  list<array{unit: string|null, qty: int|string|null}>  $rows
     */
    public function lock(int $bundleId, array $rows): void
    {
        $this->lockProducts($bundleId, $this->componentIds($rows));
    }

    /**
     * NF-142: the bundle and the products of the new composition in one ascending query, the order of checkout. The
     * insert of the rows takes shared locks on them through the foreign keys, so locking the bundle alone could deadlock
     * with a checkout that holds a component and waits for the bundle.
     *
     * @param  list<int>  $componentIds
     * @return Collection<int, Product>
     */
    private function lockProducts(int $bundleId, array $componentIds): Collection
    {
        return Product::withTrashed()->whereIn('id', [$bundleId, ...$componentIds])->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Products named by the form rows (of a variant: its card); rows that name nothing are refused later.
     *
     * @param  list<array{unit: string|null, qty: int|string|null}>  $rows
     * @return list<int>
     */
    private function componentIds(array $rows): array
    {
        $products = [];
        $variants = [];

        foreach (array_slice($rows, 0, BundleFeatures::MAX_ITEMS_LIMIT) as $row) {
            if (preg_match('/^([pv]):(\d+)$/', (string) ($row['unit'] ?? ''), $match) === 1) {
                if ($match[1] === 'p') {
                    $products[] = (int) $match[2];
                } else {
                    $variants[] = (int) $match[2];
                }
            }
        }

        foreach ($this->loader->variants($variants) as $variant) {
            $products[] = $variant->product_id;
        }

        return array_values(array_unique($products));
    }

    /**
     * Turns the form rows into unsaved models, refusing what cannot be a component (BN-04).
     *
     * @param  list<array{unit: string|null, qty: int|string|null}>  $rows
     * @return list<BundleItem>
     */
    private function normalize(Product $bundle, array $rows, bool $complete = true): array
    {
        $max = $this->features->maxItems();

        if ($rows === [] && $complete) {
            throw BundleException::of('empty');
        }

        if (count($rows) > $max) {
            throw BundleException::of('too_many', ['max' => $max]);
        }

        $keys = [];

        foreach ($rows as $index => $row) {
            $unit = (string) ($row['unit'] ?? '');

            if (preg_match('/^([pv]):(\d+)$/', $unit, $match) !== 1) {
                throw BundleException::of('choose_unit', row: $index);
            }

            $qty = filter_var($row['qty'] ?? null, FILTER_VALIDATE_INT);

            if ($qty === false || $qty < 1 || $qty > BundleFeatures::MAX_PART_QTY) {
                throw BundleException::of('qty', ['max' => BundleFeatures::MAX_PART_QTY], $index);
            }

            $keys[$index] = [$match[1], (int) $match[2], $qty];
        }

        $variants = $this->loader->variants(array_values(array_map(fn (array $key): int => $key[1], array_filter($keys, fn (array $key): bool => $key[0] === 'v'))));
        $models = [];
        $seen = [];
        $total = 0;

        foreach ($keys as $index => [$kind, $id, $qty]) {
            if ($kind === 'v') {
                $variant = $variants->get($id);

                if ($variant === null || $variant->trashed()) {
                    throw BundleException::of('deleted', row: $index);
                }

                [$productId, $variantId] = [$variant->product_id, $variant->id];
            } else {
                [$productId, $variantId] = [$id, null];
            }

            if (isset($seen[$productId.':'.($variantId ?? 0)])) {
                throw BundleException::of('duplicate', row: $index);
            }

            if ($productId === $bundle->id) {
                throw BundleException::of('self', row: $index);
            }

            $seen[$productId.':'.($variantId ?? 0)] = true;
            $total += $qty;
            $models[$index] = (new BundleItem)->fill([
                'bundle_id' => (int) $bundle->id, 'product_id' => $productId, 'variant_id' => $variantId,
                'variant_key' => $variantId ?? 0, 'qty' => $qty, 'sort_order' => $index,
            ]);
        }

        if ($complete && $total < BundleFeatures::MIN_ITEMS_LIMIT) {
            throw BundleException::of('too_few');
        }

        return array_values($models);
    }

    /**
     * @param  list<BundlePart>  $parts
     */
    private function assertParts(Product $bundle, array $parts): void
    {
        foreach ($parts as $index => $part) {
            $product = $part->product;

            if ($product === null || $product->trashed()) {
                throw BundleException::of('deleted', row: $index);
            }

            // Nesting is refused here, whatever the caller (BN-04).
            if ($product->isBundle()) {
                throw BundleException::of('nested', ['name' => $product->name], $index);
            }

            if (($part->variantId === null) === (bool) $product->has_variants) {
                throw BundleException::of($part->variantId === null ? 'variant_required' : 'deleted', ['name' => $product->name], $index);
            }

            if ($product->price_on_request) {
                throw BundleException::of('price_on_request', ['name' => $product->name], $index);
            }
        }

        $required = $this->availability->strictestAge($parts);
        $own = $this->age->forProduct($bundle);

        if ($required !== null && AgeRestriction::max($own, $required) !== $own) {
            throw BundleException::of('age', ['age' => $required->badge()], field: 'age_restriction');
        }
    }

    private function discount(BundlePriceMode $mode, ?string $discount, int $sum): ?string
    {
        if ($mode === BundlePriceMode::Fixed) {
            return null;
        }

        $discount = str_replace(',', '.', trim((string) $discount));
        $discount = $discount === '' ? '0' : $discount;

        if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $discount) !== 1
            || ($mode === BundlePriceMode::Percent && bccomp($discount, '99.99', 2) > 0)
            || ($mode === BundlePriceMode::Amount && Money::fromRubles($discount) >= $sum)) {
            throw BundleException::of($mode === BundlePriceMode::Percent ? 'discount_percent' : 'discount_amount', field: 'bundle_discount');
        }

        return bcadd($discount, '0', 2);
    }

    /**
     * «ART × 2» lines of a composition for the audit journal (articles and numbers only).
     *
     * @param  list<BundleItem>  $rows
     * @param  list<BundlePart>|null  $parts
     * @return list<string>
     */
    private function describe(array $rows, ?array $parts = null): array
    {
        if ($rows === []) {
            return [];
        }

        $parts ??= $this->loader->parts([$rows[0]->bundle_id], [$rows[0]->bundle_id => $rows])[$rows[0]->bundle_id];

        return array_map(fn (BundlePart $part): string => ($part->unit()->sku ?? '?').' × '.$part->qty, $parts);
    }
}
