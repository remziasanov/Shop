<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\AuditAction;
use App\Exceptions\StockOperationException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Variants\VariantLabel;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Корректировка остатка» (SJ-11, SJ-17): the reason from the settings and a comment, {@see StockService::adjust()},
 * and the entry of the admin journal.
 */
final class StockAdjuster
{
    public const MAX_COMMENT = 255;

    public function __construct(
        private readonly StockService $stock,
        private readonly WarehouseSettings $settings,
        private readonly AuditLogger $audit,
        private readonly VariantLabel $labels,
    ) {}

    /** Whether the reason is the one marked in the settings as needing a comment (SJ-11). */
    public function needsComment(?string $reason): bool
    {
        return $reason !== null && $reason !== '' && $reason === $this->settings->adjustment_comment_reason;
    }

    /**
     * @return int the new stock
     *
     * @throws ValidationException
     * @throws StockOperationException
     */
    public function adjust(Stockable $unit, int $value, bool $relative, string $reason, ?string $comment, User $user): int
    {
        $comment = trim((string) $comment);
        $errors = [];

        if (! in_array($reason, $this->settings->adjustment_reasons, true)) {
            $errors['reason'] = __('stock_journal.adjust.errors.reason');
        }

        if (mb_strlen($comment) > self::MAX_COMMENT) {
            $errors['comment'] = __('stock_journal.adjust.errors.comment_long', ['max' => self::MAX_COMMENT]);
        } elseif ($comment === '' && $this->needsComment($reason)) {
            $errors['comment'] = __('stock_journal.adjust.errors.comment_required');
        }

        if (! $relative && $value < 0) {
            $errors['value'] = __('stock_journal.adjust.errors.negative_value');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $productId = $unit->stockProductId();
        $variantId = $unit->stockVariantId();
        $text = mb_substr($comment === '' ? $reason : $reason.': '.$comment, 0, self::MAX_COMMENT);

        // The label is passed to the journal, so it looks up none itself (SJ-03).
        $labels = $unit instanceof ProductVariant ? [$unit->id => $this->labels->for($unit)] : [];

        return DB::transaction(function () use ($unit, $value, $relative, $reason, $user, $productId, $variantId, $text, $labels): int {
            // Lock order of 19.5 (product, then variant) before the «before» figure is read.
            $product = Product::withTrashed()->whereKey($productId)->lockForUpdate()->first();
            $locked = $variantId === null ? $product : ProductVariant::withTrashed()->whereKey($variantId)->lockForUpdate()->first();
            $before = $locked?->stock_qty;

            $after = $this->stock->adjust($unit, $value, $relative, StockContext::by($user)->withComment($text)->withVariantLabels(array_filter($labels)));

            $this->audit->record(AuditAction::StockAdjusted, $user, $product, array_filter([
                'variant_id' => $variantId,
                'before' => $before,
                'after' => $after,
                'reason' => $reason,
            ], fn (mixed $value): bool => $value !== null));

            return $after;
        });
    }
}
