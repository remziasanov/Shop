<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\StatusChangeSource;
use App\Enums\StockMovementReason;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Automation\AutomationDispatcher;
use App\Services\Integrations\Webhooks\StockWebhooks;
use App\Services\Variants\VariantLabel;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes the stock movement journal (SJ-01…SJ-08, D-274, D-275). Called by {@see StockService} only, inside the
 * transaction of the operation: the units are watched while their figures are still the locked «before», and after the
 * change one multi-row INSERT records those that differ. It adds no read queries, except for the labels of variants
 * the caller did not name (manual operations).
 *
 * Bound as scoped: {@see during()} keeps a context for everything run inside it (an import).
 */
final class StockJournal
{
    private const CHUNK_SIZE = 500;

    /** Reasons an ambient context may replace: they only say «somebody set the figure». */
    private const GENERIC_REASONS = [StockMovementReason::Manual, StockMovementReason::Bulk, StockMovementReason::Initial];

    private ?StockContext $ambient = null;

    /** @var (Closure(): array<int, string>)|null labels of the ambient context that are not loaded yet */
    private ?Closure $pendingLabels = null;

    public function __construct(
        private readonly VariantLabel $labels,
        private readonly StockActorResolver $actors,
    ) {}

    /**
     * Run $work with a context that applies to every stock operation inside it (the previous one is restored, also
     * on exceptions): the import is the document and its starter the author.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function during(StockContext $context, Closure $work): mixed
    {
        [$previous, $previousLabels] = [$this->ambient, $this->pendingLabels];
        [$this->ambient, $this->pendingLabels] = [$context, null];

        try {
            return $work();
        } finally {
            [$this->ambient, $this->pendingLabels] = [$previous, $previousLabels];
        }
    }

    /**
     * Remember the figures of locked units, before they are changed.
     *
     * @param  iterable<Product|ProductVariant>  $units
     */
    public function watch(iterable $units): StockWatch
    {
        $entries = [];

        foreach ($units as $unit) {
            $entries[] = ['unit' => $unit, 'stock' => $unit->stock_qty, 'reserved' => (int) $unit->reserved_qty];
        }

        return new StockWatch($entries);
    }

    /**
     * Record the watched units whose stock or reserved figure changed, in one INSERT (chunks of 500).
     *
     * @param  bool  $countStartedTracking  a receipt that starts tracking brought the goods: its delta is the new stock
     * @param  array<string, array{qty: int, skus: list<string>}>  $bundles  BN-36: by unit key («p:5», «v:7»), how much
     *                                                                       of the movement went in bundles and which
     */
    public function record(StockWatch $watch, StockContext $context, bool $countStartedTracking = false, array $bundles = []): void
    {
        $changed = [];

        foreach ($watch->entries as $entry) {
            if ($entry['unit']->stock_qty !== $entry['stock'] || (int) $entry['unit']->reserved_qty !== $entry['reserved']) {
                $changed[] = $entry;
            }
        }

        if ($changed === []) {
            return;
        }

        $context = $this->resolve($context);
        $labels = $this->variantLabels($changed, $context);
        $now = now();
        $rows = [];

        foreach ($changed as $entry) {
            $unit = $entry['unit'];
            $stock = $unit->stock_qty;
            $reserved = (int) $unit->reserved_qty;
            $variantId = $unit instanceof ProductVariant ? $unit->id : null;
            $label = $variantId === null ? null : ($labels[$variantId] ?? '');
            $inBundles = $bundles[$variantId === null ? 'p:'.$unit->id : 'v:'.$variantId] ?? null;

            $rows[] = [
                'product_id' => $unit instanceof ProductVariant ? $unit->product_id : $unit->id,
                'variant_id' => $variantId,
                'is_variant_row' => $variantId !== null,
                'sku' => mb_substr((string) $unit->sku, 0, 100),
                'variant_label' => $label === null || $label === '' ? null : mb_substr($label, 0, 150),
                'reason' => ($context->reason ?? throw new LogicException('A stock movement needs a reason.'))->value,
                'stock_before' => $entry['stock'],
                'stock_after' => $stock,
                'reserved_before' => $entry['reserved'],
                'reserved_after' => $reserved,
                'stock_delta' => $this->stockDelta($unit, $entry['stock'], $context->reason, $countStartedTracking),
                'reserved_delta' => $reserved - $entry['reserved'],
                'source_type' => $context->documentType?->value,
                'source_id' => $context->documentId,
                'source_number' => $context->documentNumber === null ? null : mb_substr($context->documentNumber, 0, 32),
                'user_id' => $context->userId,
                'actor' => ($context->actor ?? StatusChangeSource::System)->value,
                'comment' => $context->comment === null || $context->comment === '' ? null : mb_substr($context->comment, 0, 255),
                'created_at' => $now,
                'bundle_qty' => $inBundles['qty'] ?? null,
                'bundle_skus' => $inBundles === null ? null : mb_substr(implode(', ', $inBundles['skus']), 0, 150),
            ];
        }

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }

        // WH-10: nothing while webhooks are off or no address takes stock changes.
        app(StockWebhooks::class)->touch(array_column($changed, 'unit'));
        // AR-05: nothing while the rules are off or none listens to «low stock».
        app(AutomationDispatcher::class)->stockChanged($watch);
    }

    /**
     * SJ-02: the goods that moved. Switching tracking on or off moves none (except a receipt that starts it), and the
     * card row of a variants switch carries none: the rows of the variants do.
     */
    private function stockDelta(Product|ProductVariant $unit, ?int $before, ?StockMovementReason $reason, bool $countStartedTracking): int
    {
        $after = $unit->stock_qty;

        if ($after === null || ($reason === StockMovementReason::VariantsChanged && $unit instanceof Product)) {
            return 0;
        }

        if ($before === null) {
            return $countStartedTracking ? $after : 0;
        }

        return $after - $before;
    }

    /**
     * Labels of the variants an ambient context may change (an import chunk): $loader runs at most once, and only when
     * a movement of a variant without a known label is written. A chunk that changes no stock asks for nothing.
     *
     * @param  Closure(): array<int, string>  $loader  by variant id
     */
    public function rememberVariantLabelsLazily(Closure $loader): void
    {
        $this->pendingLabels = $this->ambient === null ? null : $loader;
    }

    /**
     * The ambient context first, then the author: the signed-in staff member, else the system.
     */
    private function resolve(StockContext $context): StockContext
    {
        $ambient = $this->ambient;
        $userId = $ambient->userId ?? $context->userId;
        $actor = $ambient->actor ?? $context->actor;

        if ($userId === null && ($actor === null || $actor === StatusChangeSource::Admin)) {
            $userId = $this->actors->userId();
        }

        $actor ??= $userId === null ? StatusChangeSource::System : StatusChangeSource::Admin;
        $reason = $context->reason;

        if ($ambient?->reason !== null && ($reason === null || in_array($reason, self::GENERIC_REASONS, true))) {
            $reason = $ambient->reason;
        }

        return new StockContext(
            reason: $reason,
            userId: $userId,
            actor: $actor,
            documentType: $ambient->documentType ?? $context->documentType,
            documentId: $ambient?->documentType !== null ? $ambient->documentId : $context->documentId,
            documentNumber: $ambient?->documentType !== null ? $ambient->documentNumber : $context->documentNumber,
            comment: $context->comment ?? $ambient?->comment,
            // What the caller knows about this very change beats what was looked up for the whole chunk.
            variantLabels: $context->variantLabels + ($ambient->variantLabels ?? []),
        );
    }

    /**
     * @param  list<array{unit: Product|ProductVariant, stock: int|null, reserved: int}>  $changed
     * @return array<int, string>
     */
    private function variantLabels(array $changed, StockContext $context): array
    {
        $unknown = [];

        foreach ($changed as $entry) {
            if ($entry['unit'] instanceof ProductVariant && ! isset($context->variantLabels[$entry['unit']->id])) {
                $unknown[] = $entry['unit'];
            }
        }

        $known = $context->variantLabels;

        if ($unknown !== [] && $this->pendingLabels !== null) {
            $loaded = ($this->pendingLabels)();
            $this->pendingLabels = null;
            $this->ambient = $this->ambient?->withVariantLabels($loaded);
            $known += $loaded;
            $unknown = array_values(array_filter($unknown, fn (ProductVariant $unit): bool => ! isset($known[$unit->id])));
        }

        return $known + $this->labels->forMany($unknown);
    }
}
