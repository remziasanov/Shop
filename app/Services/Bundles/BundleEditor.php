<?php

declare(strict_types=1);

namespace App\Services\Bundles;

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\BundleChoiceMode;
use App\Enums\BundlePriceMode;
use App\Enums\PriceChangeSource;
use App\Exceptions\BundleException;
use App\Models\BundleItem;
use App\Models\BundleItemVariant;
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
     * A row is `unit` = «p:{product}», «v:{variant}» or «c:{card}» (the buyer chooses, BN-58) and `qty`; a «c:» row also
     * carries `choice` («any» or «list») and, for a list, `variants`.
     *
     * @param  list<array<string, mixed>>  $rows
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
            $old = $this->loader->rows([$locked->id], true)[$locked->id] ?? [];
            $parts = $this->loader->parts([$locked->id], [$locked->id => $wanted])[$locked->id];
            $this->assertParts($locked, $parts, $wanted);

            $sum = $this->sum($parts);
            $discount = $this->discount($mode, $discount, $sum);
            $previousMode = $locked->bundle_price_mode;

            $was = $this->describe($old);
            $now = $this->describe($wanted, $parts);

            BundleItem::query()->where('bundle_id', $locked->id)->delete();

            $entries = [];

            foreach ($wanted as $row) {
                $row->save();

                foreach ($row->choiceList ?? [] as $variantId) {
                    $entries[] = ['bundle_item_id' => $row->id, 'variant_id' => $variantId];
                }
            }

            if ($entries !== []) {
                BundleItemVariant::query()->insert($entries);
            }

            $locked->forceFill([
                'bundle_price_mode' => $mode,
                'bundle_discount' => $discount,
                'bundle_parts_price' => Money::toRubles($sum),
                'bundle_version' => $locked->bundle_version + 1,
                'bundle_has_choice' => BundleChoice::open($parts) !== [],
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
     * @param  list<array<string, mixed>>  $rows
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
        $this->assertParts($bundle, $parts, $wanted);

        if ($complete) {
            $this->discount($mode, $discount, $this->sum($parts));
        }
    }

    /**
     * BN-61: the retail sum of the composition, a choosable row at its base variant.
     *
     * @param  list<BundlePart>  $parts
     */
    private function sum(array $parts): int
    {
        $base = BundleChoice::base($parts, $this->features->choicePriceBase());

        return $base === null ? 0 : (int) $this->pricer->retailSum($base);
    }

    /**
     * Takes the locks of a save ahead of it, for a caller that writes the bundle card in the same transaction first
     * (the product form). Must be the first locks of that transaction.
     *
     * @param  list<array<string, mixed>>  $rows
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
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private function componentIds(array $rows): array
    {
        $products = [];
        $variants = [];

        foreach (array_slice($rows, 0, BundleFeatures::MAX_ITEMS_LIMIT) as $row) {
            if (preg_match('/^([pvc]):(\d+)$/', (string) ($row['unit'] ?? ''), $match) === 1) {
                if ($match[1] !== 'v') {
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
     * @param  list<array<string, mixed>>  $rows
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

            if (preg_match('/^([pvc]):(\d+)$/', $unit, $match) !== 1) {
                throw BundleException::of('choose_unit', row: $index);
            }

            // BN-56: no row that lets the buyer choose while the choice is off.
            if ($match[1] === 'c' && ! $this->features->choiceAllowed()) {
                throw BundleException::of('choice_off', row: $index);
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
        $fixedCards = [];
        $choiceCards = [];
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

            // One card is either chosen from or composed of fixed variants, never both (D-360).
            if (isset($seen[$productId.':'.($variantId ?? 0)]) || ($kind === 'c' ? isset($fixedCards[$productId]) : isset($choiceCards[$productId]))) {
                throw BundleException::of('duplicate', row: $index);
            }

            if ($productId === $bundle->id) {
                throw BundleException::of('self', row: $index);
            }

            $seen[$productId.':'.($variantId ?? 0)] = true;
            $total += $qty;
            $model = (new BundleItem)->fill([
                'bundle_id' => (int) $bundle->id, 'product_id' => $productId, 'variant_id' => $variantId,
                'variant_key' => $variantId ?? 0, 'qty' => $qty, 'sort_order' => $index,
            ]);

            if ($kind === 'c') {
                $choiceCards[$productId] = true;

                if (count($choiceCards) > $this->features->choiceMaxRows()) {
                    throw BundleException::of('choice_rows', ['max' => $this->features->choiceMaxRows()], $index);
                }

                $mode = BundleChoiceMode::tryFrom((string) ($rows[$index]['choice'] ?? '')) ?? BundleChoiceMode::Any;

                if (! $mode->isOpen()) {
                    throw BundleException::of('choose_unit', row: $index);
                }

                $model->forceFill(['choice' => $mode]);
                $model->choiceList = $mode === BundleChoiceMode::List ? $this->listed((array) ($rows[$index]['variants'] ?? []), $index) : null;
            } else {
                $fixedCards[$productId] = true;
            }

            $models[$index] = $model;
        }

        if ($complete && $total < BundleFeatures::MIN_ITEMS_LIMIT) {
            throw BundleException::of('too_few');
        }

        return array_values($models);
    }

    /**
     * The variant ids of a `list` row: two or more, not above the limit of the settings.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private function listed(array $values, int $row): array
    {
        $ids = [];

        foreach ($values as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id === false) {
                throw BundleException::of('choice_foreign', row: $row);
            }

            $ids[$id] = $id;
        }

        if (count($ids) < 2) {
            throw BundleException::of('choice_list_min', row: $row);
        }

        if (count($ids) > $this->features->choiceMaxVariants()) {
            throw BundleException::of('choice_variants', ['max' => $this->features->choiceMaxVariants()], $row);
        }

        return array_values($ids);
    }

    /**
     * @param  list<BundlePart>  $parts
     * @param  list<BundleItem>  $rows  the same rows, by position
     */
    private function assertParts(Product $bundle, array $parts, array $rows): void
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

            if (! $part->isOpen() && ($part->variantId === null) === (bool) $product->has_variants) {
                throw BundleException::of($part->variantId === null ? 'variant_required' : 'deleted', ['name' => $product->name], $index);
            }

            if ($part->isOpen() && ! $product->has_variants) {
                throw BundleException::of('choice_no_variants', ['name' => $product->name], $index);
            }

            if ($product->price_on_request) {
                throw BundleException::of('price_on_request', ['name' => $product->name], $index);
            }
        }

        foreach ($parts as $index => $part) {
            if (! $part->isOpen() || $part->product === null) {
                continue;
            }

            $listed = $rows[$index]->choiceList;

            if ($listed !== null) {
                $variants = $this->loader->variants($listed);

                foreach ($listed as $variantId) {
                    $variant = $variants->get($variantId);

                    if ($variant === null || $variant->trashed() || $variant->product_id !== $part->productId) {
                        throw BundleException::of('choice_foreign', row: $index);
                    }
                }
            }

            if ($part->options === []) {
                throw BundleException::of('choice_no_active', ['name' => $part->product->name], $index);
            }

            if ($part->choice === BundleChoiceMode::Any && count($part->options) > $this->features->choiceMaxVariants()) {
                throw BundleException::of('choice_too_many_any', ['name' => $part->product->name, 'max' => $this->features->choiceMaxVariants()], $index);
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
     * «ART × 2» lines of a composition for the audit journal (articles and numbers only); a choosable row is «ART[*]» or
     * «ART[A|B]» (BN-69).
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

        $lines = [];

        foreach ($parts as $part) {
            if (! $part->isOpen()) {
                $lines[] = ($part->unit()->sku ?? '?').' × '.$part->qty;

                continue;
            }

            $listed = $rows[$part->position]->choiceList ?? null;
            $inside = $listed === null ? '*' : $this->loader->variants($listed)->pluck('sku')->sort()->implode('|');
            $lines[] = ($part->product->sku ?? '?').'['.$inside.'] × '.$part->qty;
        }

        return $lines;
    }
}
