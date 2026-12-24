<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\AuditAction;
use App\Enums\PriceChangeSource;
use App\Enums\PriceRuleAction;
use App\Enums\ReceivingCostMode;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Exceptions\ReceivingException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Pricing\PriceRuleData;
use App\Services\Pricing\PriceRuleRepository;
use App\Services\Pricing\RuleProductMatcher;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use App\Services\Users\AuditLogger;
use App\Services\Variants\VariantLabel;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Receipts of goods (RC-02…RC-09). A draft changes nothing. Posting locks the document, adds the stock through
 * {@see StockService::receive()} and, with the checkbox of the document, writes the purchase prices through the models
 * (price history and recalculation), all in one transaction. Cancelling takes exactly the accepted quantities back, or
 * refuses as a whole. Every write checks the right and the `version` of the document.
 */
final class ReceivingService
{
    public const MAX_LINES = 500;

    public const MAX_QTY = 100000;

    /** Largest value of a decimal(12,2) column, in kopecks. */
    private const MAX_KOPECKS = 999_999_999_999;

    /** RC-05: a price that differs more than this much from the current one is pointed out, percent. */
    private const PRICE_JUMP_PERCENT = 50;

    public function __construct(
        private readonly StockService $stock,
        private readonly DocumentNumberGenerator $numbers,
        private readonly WarehouseSettings $settings,
        private readonly PriceChangeContext $priceContext,
        private readonly VariantLabel $labels,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function create(array $header, array $lines, User $user): StockReceipt
    {
        $this->authorize($user, 'create', StockReceipt::class);
        $data = $this->header($header + ['update_costs' => $this->settings->receiving_update_costs]);

        return DB::transaction(function () use ($data, $lines, $user): StockReceipt {
            $receipt = new StockReceipt($data);
            $receipt->number = $this->numbers->next(StockDocumentType::Receipt);
            $receipt->created_by_user_id = $user->id;
            $receipt->updated_by_user_id = $user->id;
            $receipt->save();

            if ($lines !== []) {
                $this->merge($receipt, $lines);
                $this->totals($receipt);
                $receipt->save();
            }

            return $receipt;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $header
     */
    public function saveHeader(int $id, array $header, int $version, User $user): StockReceipt
    {
        $data = $this->header($header);

        return $this->draft($id, $version, $user, function (StockReceipt $receipt) use ($data): void {
            $receipt->fill($data);
        });
    }

    /**
     * Adds lines; the same unit is merged into one line, quantities summed, the price of the last one (RC-03).
     *
     * @param  list<array<string, mixed>>  $lines  `product_id`, `variant_id`, `qty`, `price` (rubles or null)
     * @return array{receipt: StockReceipt, warnings: list<string>}
     */
    public function addLines(int $id, array $lines, int $version, User $user): array
    {
        $warnings = [];
        $receipt = $this->draft($id, $version, $user, function (StockReceipt $receipt) use ($lines, &$warnings): void {
            $warnings = $this->merge($receipt, $lines)->warnings;
        });

        return ['receipt' => $receipt, 'warnings' => $warnings];
    }

    /**
     * @param  array{qty?: mixed, price?: mixed}  $changes
     */
    public function updateLine(int $id, int $itemId, array $changes, int $version, User $user): StockReceipt
    {
        return $this->draft($id, $version, $user, function (StockReceipt $receipt) use ($itemId, $changes): void {
            $item = StockReceiptItem::query()->where('receipt_id', $receipt->id)->findOrFail($itemId);

            if (array_key_exists('qty', $changes)) {
                $item->qty = $this->quantity($changes['qty']);
            }

            if (array_key_exists('price', $changes)) {
                $price = $this->price($changes['price']);
                $item->price = $price === null ? null : Money::toRubles($price);
            }

            $item->forceFill(['total' => $this->lineTotal($item->qty, $item->price)])->save();
        });
    }

    /**
     * @param  list<int>  $itemIds
     */
    public function removeLines(int $id, array $itemIds, int $version, User $user): StockReceipt
    {
        return $this->draft($id, $version, $user, function (StockReceipt $receipt) use ($itemIds): void {
            StockReceiptItem::query()->where('receipt_id', $receipt->id)->whereIn('id', $itemIds)->delete();
        });
    }

    /** Only a draft can be deleted (RC-09). */
    public function delete(int $id, int $version, User $user): void
    {
        $data = DB::transaction(function () use ($id, $version, $user): array {
            $receipt = $this->lock($id);
            $this->authorize($user, 'delete', $receipt);
            $this->assertDraft($receipt, $version);
            $data = $this->auditData($receipt);
            $receipt->delete();

            return $data;
        }, 3);

        $this->audit->record(AuditAction::StockReceiptDeleted, $user, data: $data);
    }

    /**
     * «Создать копию»: a new draft with the same header and the lines that can still be added (RC-08). A line whose
     * unit was deleted, or whose product has modifications now, is left out and named.
     *
     * @return array{receipt: StockReceipt, skipped: list<string>}
     */
    public function copy(StockReceipt $source, User $user): array
    {
        $items = $source->items()->get();
        [$products, $variants] = $this->units($items);
        $lines = [];
        $skipped = [];

        foreach ($items as $item) {
            $unit = $this->unit($item, $products, $variants);

            if ($unit === null || $this->isDeleted($unit) || ($unit instanceof ProductVariant && ! $unit->stockProduct()->has_variants)) {
                $skipped[] = $item->sku.' — '.$item->name.($item->variant_label === null ? '' : ' ('.$item->variant_label.')');

                continue;
            }

            $lines[] = ['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'qty' => $item->qty, 'price' => $item->price];
        }

        $copy = $this->create([
            'supplier' => $source->supplier,
            'comment' => $source->comment,
            'update_costs' => $source->update_costs,
            'start_tracking' => $source->start_tracking,
        ], $lines, $user);

        return ['receipt' => $copy, 'skipped' => $skipped];
    }

    /**
     * RC-05: what posting would do, nothing is written.
     *
     * @return array{lines: list<array{title: string, stock: int|null, qty: int, after: int|null, cost: int|null, new_cost: int|null, warnings: list<string>}>, cost_changes: int, repriced: int}
     */
    public function preview(StockReceipt $receipt): array
    {
        $items = $receipt->items()->get();
        [$products, $variants] = $this->units($items);
        $lines = [];
        $changed = [];

        foreach ($items as $item) {
            $unit = $this->unit($item, $products, $variants);
            $title = $item->sku.' — '.$item->name.($item->variant_label === null ? '' : ' ('.$item->variant_label.')');

            if ($unit === null) {
                $lines[] = ['title' => $title, 'stock' => null, 'qty' => $item->qty, 'after' => null, 'cost' => null, 'new_cost' => null, 'warnings' => [__('receiving.warnings.gone')]];

                continue;
            }

            $warnings = [];
            $deleted = $this->isDeleted($unit);
            $stock = $unit->stock_qty;
            $tracked = $stock !== null || $receipt->start_tracking;
            $after = ! $deleted && $tracked ? (int) $stock + $item->qty : $stock;

            if ($deleted) {
                $warnings[] = __('receiving.warnings.gone');
            } elseif ($stock === null) {
                $warnings[] = __($receipt->start_tracking ? 'receiving.warnings.starts_tracking' : 'receiving.warnings.untracked');
            }

            if (! $unit->is_active || ($unit instanceof ProductVariant && ! $unit->stockProduct()->is_active)) {
                $warnings[] = __('receiving.warnings.inactive');
            }

            $cost = $this->effectiveCost($unit);
            $price = $item->price === null ? null : Money::fromRubles($item->price);

            if ($price !== null && $price > 0 && $cost !== null && $cost > 0 && abs($price - $cost) * 100 > $cost * self::PRICE_JUMP_PERCENT) {
                $warnings[] = __('receiving.warnings.price_jump', ['percent' => self::PRICE_JUMP_PERCENT, 'cost' => Money::format($cost)]);
            }

            $new = null;

            if ($receipt->update_costs && ! $deleted) {
                // A price of 0 is «no price» (a free line of a delivery must not zero the purchase price).
                if ($price === null || $price === 0) {
                    $warnings[] = __('receiving.warnings.no_price');
                } else {
                    $new = $this->newCost($cost, $stock, $item->qty, $price);

                    if ($new !== $cost) {
                        $changed[$item->product_id] = true;
                    }
                }
            }

            $lines[] = ['title' => $title, 'stock' => $stock, 'qty' => $item->qty, 'after' => $after, 'cost' => $cost, 'new_cost' => $new, 'warnings' => $warnings];
        }

        $ids = array_keys($changed);

        return ['lines' => $lines, 'cost_changes' => count($ids), 'repriced' => $this->repriced($ids)];
    }

    /**
     * RC-06: posts the draft in one transaction.
     */
    public function post(int $id, int $version, User $user): StockReceipt
    {
        $receipt = DB::transaction(function () use ($id, $version, $user): StockReceipt {
            $receipt = $this->lock($id);
            $this->authorize($user, 'post', $receipt);
            $this->assertDraft($receipt, $version);

            /** @var Collection<int, StockReceiptItem> $items */
            $items = $receipt->items()->get();

            if ($items->isEmpty()) {
                throw ReceivingException::make('empty');
            }

            $lines = $items->filter(fn (StockReceiptItem $item): bool => $this->isReferenced($item))->values();
            $results = $this->stock->receive(
                $lines->map(fn (StockReceiptItem $item): StockQuantity => new StockQuantity((int) $item->product_id, $item->variant_id, $item->qty))->values()->all(),
                $this->context($receipt, $lines, $user),
                $receipt->start_tracking,
            );
            $applied = [];
            $before = [];

            foreach ($results as $index => $result) {
                $applied[$lines[$index]->id] = $result->applied;
                $before[$lines[$index]->id] = $result->stockBefore;
            }

            $costs = $receipt->update_costs ? $this->writeCosts($lines, $before, $user) : [];

            foreach ($items as $item) {
                $item->applied_qty = $applied[$item->id] ?? 0;
                [$item->prev_cost_price, $item->new_cost_price] = $costs[$item->id] ?? [null, null];
                $item->save();
            }

            $receipt->status = StockDocumentStatus::Posted;
            $receipt->posted_at = now();
            $receipt->posted_by_user_id = $user->id;
            $this->touch($receipt, $user);

            return $receipt;
        }, 3);

        $this->audit->record(AuditAction::StockReceiptPosted, $user, $receipt, $this->auditData($receipt));

        return $receipt;
    }

    /**
     * RC-08: takes the accepted quantities back. A purchase price is restored only where it is still the one this
     * receipt wrote.
     *
     * @return list<string> the units whose purchase price was changed later and is left as it is
     *
     * @throws StockOperationException the goods are already sold or reserved: nothing is cancelled
     */
    public function cancel(int $id, string $reason, int $version, User $user): array
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ReceivingException::make('cancel_reason');
        }

        $kept = [];
        $receipt = DB::transaction(function () use ($id, $reason, $version, $user, &$kept): StockReceipt {
            $kept = [];
            $receipt = $this->lock($id);
            $this->authorize($user, 'post', $receipt);

            if ($receipt->status !== StockDocumentStatus::Posted) {
                throw ReceivingException::make('not_posted');
            }

            $this->assertVersion($receipt, $version);
            $items = $receipt->items()->get();
            $lines = $items->filter(fn (StockReceiptItem $item): bool => $this->isReferenced($item) && (int) $item->applied_qty > 0)->values();

            if ($lines->isNotEmpty()) {
                $this->stock->withdraw(
                    $lines->map(fn (StockReceiptItem $item): StockQuantity => new StockQuantity((int) $item->product_id, $item->variant_id, (int) $item->applied_qty))->values()->all(),
                    $this->context($receipt, $lines, $user)->withComment($reason),
                );
            }

            $kept = $this->restoreCosts($items, $user);
            $receipt->status = StockDocumentStatus::Cancelled;
            $receipt->cancelled_at = now();
            $receipt->cancelled_by_user_id = $user->id;
            $receipt->cancel_reason = $reason;
            $this->touch($receipt, $user);

            return $receipt;
        }, 3);

        $this->audit->record(AuditAction::StockReceiptCancelled, $user, $receipt, $this->auditData($receipt));

        return $kept;
    }

    /**
     * The new purchase price of a unit in kopecks (RC-07): the price of the receipt, or the weighted average of what
     * was there and what came in, rounded half up. All integer arithmetic.
     */
    public function newCost(?int $previous, ?int $stockBefore, int $qty, int $price): int
    {
        if ($this->settings->receiving_cost_mode !== ReceivingCostMode::Average
            || $previous === null || $stockBefore === null || $stockBefore <= 0) {
            return $price;
        }

        $sum = bcadd(bcmul((string) $previous, (string) $stockBefore), bcmul((string) $price, (string) $qty));
        $units = (string) ($stockBefore + $qty);

        return (int) bcdiv(bcadd(bcmul($sum, '2'), $units), bcmul($units, '2'), 0);
    }

    // ------------------------------------------------------------------
    // Draft
    // ------------------------------------------------------------------

    /**
     * Frame of a change of a draft: lock, right, state and version, the work, totals, a new version.
     *
     * @param  \Closure(StockReceipt): void  $work
     */
    private function draft(int $id, int $version, User $user, \Closure $work): StockReceipt
    {
        return DB::transaction(function () use ($id, $version, $user, $work): StockReceipt {
            $receipt = $this->lock($id);
            $this->authorize($user, 'update', $receipt);
            $this->assertDraft($receipt, $version);
            $work($receipt);
            $this->totals($receipt);
            $this->touch($receipt, $user);

            return $receipt;
        }, 3);
    }

    private function lock(int $id): StockReceipt
    {
        return StockReceipt::query()->lockForUpdate()->findOrFail($id);
    }

    private function assertDraft(StockReceipt $receipt, int $version): void
    {
        $this->assertVersion($receipt, $version);

        if ($receipt->status !== StockDocumentStatus::Draft) {
            throw ReceivingException::make('not_draft');
        }
    }

    private function assertVersion(StockReceipt $receipt, int $version): void
    {
        if ($receipt->version !== $version) {
            $name = User::query()->whereKey($receipt->updated_by_user_id)->value('name');

            throw new StaleDocumentException(is_string($name) ? $name : null, $receipt->updated_at);
        }
    }

    private function touch(StockReceipt $receipt, User $user): void
    {
        $receipt->version++;
        $receipt->updated_by_user_id = $user->id;
        $receipt->save();
    }

    private function authorize(User $user, string $ability, StockReceipt|string $subject): void
    {
        Gate::forUser($user)->authorize($ability, $subject);
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array<string, mixed> only the fields that were given
     */
    private function header(array $header): array
    {
        $header = array_intersect_key($header, array_flip((new StockReceipt)->getFillable()));

        foreach (['supplier', 'supplier_doc_number', 'comment'] as $key) {
            if (array_key_exists($key, $header)) {
                $value = trim((string) $header[$key]);
                $header[$key] = $value === '' ? null : $value;
            }
        }

        return Validator::make($header, [
            'supplier' => ['nullable', 'string', 'max:150'],
            'supplier_doc_number' => ['nullable', 'string', 'max:60'],
            'supplier_doc_date' => ['nullable', 'date', 'before_or_equal:today'],
            'comment' => ['nullable', 'string', 'max:500'],
            'update_costs' => ['boolean'],
            'start_tracking' => ['boolean'],
        ], [], [
            'supplier' => __('receiving.fields.supplier'),
            'supplier_doc_number' => __('receiving.fields.supplier_doc_number'),
            'supplier_doc_date' => __('receiving.fields.supplier_doc_date'),
            'comment' => __('receiving.fields.comment'),
        ])->validate();
    }

    /**
     * Writes the new lines into the draft, merging those of one unit (RC-03).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function merge(StockReceipt $receipt, array $lines): ReceiptLines
    {
        /** @var array<string, StockReceiptItem> $existing */
        $existing = $receipt->items()->get()->filter(fn (StockReceiptItem $item): bool => $this->isReferenced($item))
            ->keyBy(fn (StockReceiptItem $item): string => $item->product_id.':'.($item->variant_id ?? 0))->all();
        $count = $receipt->items()->count();
        $position = (int) $receipt->items()->reorder()->max('position');

        $productIds = array_map(fn (array $line): int => (int) ($line['product_id'] ?? 0), $lines);
        $variantIds = array_filter(array_map(fn (array $line): int => (int) ($line['variant_id'] ?? 0), $lines));
        $products = Product::query()->whereIn('id', array_unique($productIds))->get()->keyBy('id');
        $variants = ProductVariant::query()->whereIn('id', array_unique($variantIds))->get()->keyBy('id');
        $labels = $this->labels->forMany($variants->values());

        $touched = [];
        $warnings = [];

        foreach ($lines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $variantId = filled($line['variant_id'] ?? null) ? (int) $line['variant_id'] : null;
            $key = $productId.':'.($variantId ?? 0);
            $qty = $this->quantity($line['qty'] ?? null);
            $price = $this->price($line['price'] ?? null);
            $item = $existing[$key] ?? null;

            if ($item === null) {
                $product = $products->get($productId);
                $variant = $variantId === null ? null : $variants->get($variantId);

                if ($product === null || ($variantId !== null && ($variant === null || $variant->product_id !== $product->id || ! $product->has_variants))) {
                    throw ReceivingException::make('unit');
                }

                if ($variantId === null && $product->has_variants) {
                    throw ReceivingException::make('card', ['name' => $product->name]);
                }

                if (++$count > self::MAX_LINES) {
                    throw ReceivingException::make('too_many', ['max' => self::MAX_LINES]);
                }

                $unit = $variant ?? $product;
                $label = $variant === null ? null : (($labels[$variant->id] ?? '') ?: $variant->sku);
                $item = new StockReceiptItem([
                    'receipt_id' => $receipt->id,
                    'product_id' => $product->id,
                    'variant_id' => $variantId,
                    'sku' => mb_substr((string) $unit->sku, 0, 100),
                    'name' => mb_substr((string) $product->name, 0, 500),
                    'variant_label' => $label === null ? null : mb_substr($label, 0, 150),
                    'qty' => $qty,
                    'price' => $price === null ? null : Money::toRubles($price),
                    'position' => ++$position,
                ]);
                $existing[$key] = $item;
            } else {
                $item->qty = $this->quantity($item->qty + $qty);

                if ($price !== null) {
                    if ($item->price !== null && Money::fromRubles($item->price) !== $price) {
                        $warnings[] = __('receiving.warnings.merged_price', ['sku' => $item->sku, 'price' => Money::format($price)]);
                    }

                    $item->price = Money::toRubles($price);
                }
            }

            $item->forceFill(['total' => $this->lineTotal($item->qty, $item->price)]);
            $touched[$key] = $item;
        }

        foreach ($touched as $item) {
            $item->save();
        }

        return new ReceiptLines(array_values($touched), $warnings);
    }

    private function totals(StockReceipt $receipt): void
    {
        $count = 0;
        $units = 0;
        $total = 0;

        foreach ($receipt->items()->get(['qty', 'total']) as $item) {
            $count++;
            $units += $item->qty;
            $total += Money::fromRubles($item->total);
        }

        if ($total > self::MAX_KOPECKS) {
            throw ReceivingException::make('total_too_big');
        }

        $receipt->items_count = $count;
        $receipt->units_count = $units;
        $receipt->total = Money::toRubles($total);
    }

    private function quantity(mixed $value): int
    {
        if (! is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > self::MAX_QTY) {
            throw ReceivingException::make('qty', ['max' => self::MAX_QTY]);
        }

        return (int) $value;
    }

    /** Kopecks, or null for an empty price. */
    private function price(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $kopecks = Money::fromRubles(is_string($value) ? $value : (string) $value);
        } catch (InvalidArgumentException) {
            throw ReceivingException::make('price');
        }

        if ($kopecks < 0 || $kopecks > self::MAX_KOPECKS) {
            throw ReceivingException::make('price');
        }

        return $kopecks;
    }

    private function lineTotal(int $qty, ?string $price): string
    {
        $total = $price === null ? 0 : Money::fromRubles($price) * $qty;

        if ($total > self::MAX_KOPECKS) {
            throw ReceivingException::make('total_too_big');
        }

        return Money::toRubles($total);
    }

    // ------------------------------------------------------------------
    // Posting
    // ------------------------------------------------------------------

    /**
     * A line refers to a unit unless its product or variant was removed for good (the foreign keys then emptied it).
     */
    private function isReferenced(StockReceiptItem $item): bool
    {
        return $item->product_id !== null && ($item->variant_id !== null || $item->variant_label === null);
    }

    /**
     * @param  Collection<int, StockReceiptItem>  $items
     * @return array{Collection<int, Product>, Collection<int, ProductVariant>} by id, deleted ones too
     */
    private function units(Collection $items): array
    {
        $products = Product::withTrashed()->whereIn('id', $items->pluck('product_id')->filter()->unique()->all())->get()->keyBy('id');
        $variants = ProductVariant::withTrashed()->whereIn('id', $items->pluck('variant_id')->filter()->unique()->all())->get()->keyBy('id');

        foreach ($variants as $variant) {
            $card = $products->get($variant->product_id);

            if ($card !== null) {
                $variant->setRelation('product', $card);
            }
        }

        return [$products->toBase(), $variants->toBase()];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, ProductVariant>  $variants
     */
    private function unit(StockReceiptItem $item, Collection $products, Collection $variants): Product|ProductVariant|null
    {
        if (! $this->isReferenced($item)) {
            return null;
        }

        if ($item->variant_id !== null) {
            return $variants->get($item->variant_id);
        }

        $product = $products->get((int) $item->product_id);

        return $product !== null && ! $product->has_variants ? $product : null;
    }

    private function isDeleted(Product|ProductVariant $unit): bool
    {
        return $unit->trashed() || ($unit instanceof ProductVariant && $unit->stockProduct()->trashed());
    }

    /** The own purchase price, for a variant without one the card's, in kopecks. */
    private function effectiveCost(Product|ProductVariant $unit): ?int
    {
        $value = $unit->cost_price;

        if ($value === null && $unit instanceof ProductVariant) {
            $value = $unit->stockProduct()->cost_price;
        }

        return $value === null ? null : Money::fromRubles($value);
    }

    /**
     * RC-07: the purchase prices of the units with a price, written through the models so that history and price rules
     * run. A variant gets its own price (it stops inheriting the card's).
     *
     * @param  Collection<int, StockReceiptItem>  $lines
     * @param  array<int, int|null>  $before  stock before the receipt, by line id
     * @return array<int, array{string|null, string}> previous own price and the new one, by line id
     */
    private function writeCosts(Collection $lines, array $before, User $user): array
    {
        [$products, $variants] = $this->units($lines);

        return $this->priceContext->run(PriceChangeSource::Receiving, null, function () use ($lines, $before, $products, $variants): array {
            $written = [];

            foreach ($lines as $item) {
                $unit = $this->unit($item, $products, $variants);

                $price = $item->price === null ? 0 : Money::fromRubles($item->price);

                if ($price === 0 || $unit === null || $this->isDeleted($unit)) {
                    continue;
                }

                $new = Money::toRubles($this->newCost($this->effectiveCost($unit), $before[$item->id] ?? null, $item->qty, $price));
                $written[$item->id] = [$unit->cost_price, $new];
                $unit->cost_price = $new;
                $unit->save();
            }

            return $written;
        }, $user->id);
    }

    /**
     * @param  Collection<int, StockReceiptItem>  $items
     * @return list<string>
     */
    private function restoreCosts(Collection $items, User $user): array
    {
        $lines = $items->filter(fn (StockReceiptItem $item): bool => $item->new_cost_price !== null && $item->new_cost_price !== $item->prev_cost_price);

        if ($lines->isEmpty()) {
            return [];
        }

        [$products, $variants] = $this->units($lines);

        return $this->priceContext->run(PriceChangeSource::Receiving, null, function () use ($lines, $products, $variants): array {
            $kept = [];

            foreach ($lines as $item) {
                $unit = $this->unit($item, $products, $variants);

                if ($unit === null) {
                    continue;
                }

                if ($unit->cost_price === null || Money::fromRubles($unit->cost_price) !== Money::fromRubles((string) $item->new_cost_price)) {
                    $kept[] = $item->sku.' — '.$item->name;

                    continue;
                }

                $unit->cost_price = $item->prev_cost_price;
                $unit->save();
            }

            return $kept;
        }, $user->id);
    }

    /**
     * @param  Collection<int, StockReceiptItem>  $lines
     */
    private function context(StockReceipt $receipt, Collection $lines, User $user): StockContext
    {
        return StockContext::by($user)
            ->withDocument(StockDocumentType::Receipt, $receipt->id, $receipt->number)
            ->withVariantLabels($lines->whereNotNull('variant_id')->pluck('variant_label', 'variant_id')->filter()->all());
    }

    /**
     * RC-05: how many of the products whose purchase price changes have an active rule based on it.
     *
     * @param  list<int>  $productIds
     */
    private function repriced(array $productIds): int
    {
        if ($productIds === []) {
            return 0;
        }

        $rules = array_filter(
            app(PriceRuleRepository::class)->activeRules(),
            fn (PriceRuleData $rule): bool => $rule->action === PriceRuleAction::CostMarkupPercent,
        );
        $matched = [];
        $wanted = array_flip($productIds);

        foreach ($rules as $rule) {
            foreach (app(RuleProductMatcher::class)->productIds($rule) as $id) {
                if (isset($wanted[$id])) {
                    $matched[$id] = true;
                }
            }
        }

        return count($matched);
    }

    /**
     * RC-12: figures only, the supplier is not written to the admin journal.
     *
     * @return array<string, mixed>
     */
    private function auditData(StockReceipt $receipt): array
    {
        return [
            'number' => $receipt->number,
            'items' => $receipt->items_count,
            'units' => $receipt->units_count,
            'total' => $receipt->total,
            'update_costs' => $receipt->update_costs,
        ];
    }
}
