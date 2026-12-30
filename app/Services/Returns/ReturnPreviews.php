<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\ReturnDisposition;
use App\Enums\StockDocumentStatus;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Certificates\CertificateSplit;
use App\Services\Loyalty\LoyaltyPayments;
use App\Settings\LoyaltySettings;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * What posting a draft would do (RT-06); nothing is written.
 */
final class ReturnPreviews
{
    public function __construct(
        private readonly ReturnLines $lines,
        private readonly ReturnAmounts $amounts,
        private readonly LoyaltyPayments $loyalty,
    ) {}

    /**
     * RT-06: what posting would do; nothing is written.
     *
     * @return array{lines: list<array{title: string, qty: int, disposition: ReturnDisposition, amount: int, calculated: int, stock: int|null, after: int|null, warnings: list<string>}>, goods: int, delivery: int, refund: int, applied: list<string>, certificate: array{part: int, min: int, max: int}|null, points: array{restore: int, revoke: int, kept: bool}|null}
     */
    public function preview(OrderReturn $return): array
    {
        $order = $return->order;
        $states = $this->lines->lineStates($order);
        $lines = [];
        $goods = 0;
        $units = $this->units($return->items()->get());
        $calculatedLines = collect();

        foreach ($return->items()->get() as $line) {
            $key = ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id);
            $state = $states[$key] ?? null;

            if ($state === null) {
                continue;
            }

            $calculated = $this->amounts->calculate($state->net, $state->sold(), $state->returned, $line->qty, $state->calculated);
            // A line whose amount was not reduced follows the calculation of this moment.
            $amount = $line->amount === $line->calc_amount ? $calculated : Money::fromRubles($line->amount);
            $unit = $units[$key] ?? null;
            $stock = $unit?->stock_qty;
            $warnings = [];

            if ($line->qty > $state->available()) {
                $warnings[] = __('returns.warnings.over', ['available' => $state->available()]);
            }

            // The refusal of the posting, shown before it.
            if ($amount > $calculated) {
                $warnings[] = __('returns.errors.amount_over', ['name' => $state->name(), 'amount' => Money::format($calculated)]);
            }

            if ($line->disposition === ReturnDisposition::Restock) {
                if ($state->gone) {
                    $warnings[] = __('returns.warnings.gone');
                } elseif ($stock === null) {
                    $warnings[] = __('returns.warnings.untracked');
                }
            }

            $calculatedLines->push($line->forceFill(['calc_amount' => Money::toRubles($calculated)]));
            $lines[] = [
                'title' => $state->sku().' — '.$state->name(),
                'qty' => $line->qty,
                'disposition' => $line->disposition,
                'amount' => $amount,
                'calculated' => $calculated,
                'stock' => $stock,
                'after' => $line->disposition === ReturnDisposition::Restock && $stock !== null && ! $state->gone ? $stock + $line->qty : $stock,
                'warnings' => $warnings,
            ];
            $goods += $amount;
        }

        $delivery = Money::fromRubles($return->delivery_refund);
        // RT-18: the rules and the promo code of the order, a reminder that the return does not change them.
        $applied = $order->discounts()->where('amount', '>', 0)->pluck('name')->map(fn (mixed $name): string => (string) $name)->all();

        if (filled($order->promo_code)) {
            $applied[] = __('returns.preview.promo', ['code' => $order->promo_code]);
        }

        return ['lines' => $lines, 'goods' => $goods, 'delivery' => $delivery, 'refund' => $goods + $delivery, 'applied' => array_values($applied), 'certificate' => $this->certificateSplit($order, $return, $goods + $delivery),
            'points' => $this->pointsPreview($order, $calculatedLines, $states)];
    }

    /**
     * LP-21, LP-22: what posting would do with points; `kept` when the setting leaves the spent ones with the shop.
     *
     * @param  Collection<int, OrderReturnItem>  $lines  with the calculated amounts of this moment
     * @param  array<int|string, ReturnLineState>  $states
     * @return array{restore: int, revoke: int, kept: bool}|null null for an order without points
     */
    private function pointsPreview(Order $order, Collection $lines, array $states): ?array
    {
        if ($order->points_held <= 0 && $order->points_accrued <= 0) {
            return null;
        }

        $plan = $this->loyalty->planReturn($order, $lines, $states, $this->lines->returnsAll($states, $this->lines->quantities($lines)));

        return $plan === null ? null : ['restore' => $plan->restore, 'revoke' => $plan->revoke, 'kept' => $order->points_held > 0 && ! app(LoyaltySettings::class)->points_restore_on_return];
    }

    /**
     * GC-22: the part of a draft that would go to the certificate by the setting (kopecks); the stored part of a posted
     * return. 0, and no query, for an order without one.
     */
    public function certificatePart(OrderReturn $return): int
    {
        if ($return->status !== StockDocumentStatus::Draft) {
            return Money::fromRubles($return->certificate_refund ?? '0');
        }

        return $this->certificateSplit($return->order, $return, Money::fromRubles($return->refund_amount))['part'] ?? 0;
    }

    /**
     * GC-22: the calculated part and its bounds for a draft of `$refund` kopecks.
     *
     * @return array{part: int, min: int, max: int}|null null for an order not paid with a certificate
     */
    private function certificateSplit(Order $order, OrderReturn $return, int $refund): ?array
    {
        $certificate = Money::fromRubles($order->certificate_amount ?? '0');

        if ($certificate <= 0) {
            return null;
        }

        $returning = [];

        foreach ($return->items()->get() as $line) {
            $returning[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] = $line->qty;
        }

        $full = $this->lines->returnsAll($this->lines->lineStates($order), $returning);
        $left = max(0, Money::fromRubles((string) $order->total) - Money::fromRubles($order->returned_amount));
        [$min, $max] = CertificateSplit::bounds($refund, $certificate, $left);

        return ['part' => CertificateSplit::propose(app(LoyaltySettings::class)->certificate_refund_mode, $refund, $certificate, $left, $full), 'min' => $min, 'max' => $max];
    }

    /**
     * The catalogue units of the lines (with stock figures), for the preview.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, OrderReturnItem>  $lines
     * @return array<int|string, Product|ProductVariant> by {@see ReturnLineState::keyOf()}
     */
    private function units($lines): array
    {
        $products = Product::query()->whereIn('id', $lines->pluck('product_id')->filter()->unique()->all())->get(['id', 'stock_qty', 'has_variants'])->keyBy('id');
        $variants = ProductVariant::query()->whereIn('id', $lines->pluck('variant_id')->filter()->unique()->all())->get(['id', 'product_id', 'stock_qty'])->keyBy('id');
        $units = [];

        foreach ($lines as $line) {
            $unit = $line->variant_id !== null ? $variants->get($line->variant_id) : $products->get((int) $line->product_id);

            if ($unit !== null && ! ($unit instanceof Product && $unit->has_variants)) {
                $units[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] = $unit;
            }
        }

        return $units;
    }
}
