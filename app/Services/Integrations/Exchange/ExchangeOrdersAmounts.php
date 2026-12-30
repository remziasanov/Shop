<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Support\Money;

/**
 * IX-08: the lines of an exported request in kopecks, so that they add up to the document total exactly. The delivery is
 * a line of its own; the promo code, automatic and points discounts keep their share of each line, the manager's
 * discount and the gift certificate are spread over the lines in proportion to what is left of them. With the full
 * document total the certificate is not spread: it is a means of payment, told by a requisite of the document.
 *
 * @phpstan-type Line array{sku: string, name: string, unit: string, qty: int, price: int, total: int, discount: int, certificate: int, service: bool}
 */
final class ExchangeOrdersAmounts
{
    /**
     * @param  bool  $parts  a bundle as its components
     * @param  bool  $fullTotal  the total of the request, certificate included
     * @return array{lines: list<Line>, total: int}
     */
    public function lines(Order $order, bool $parts, bool $fullTotal = false): array
    {
        $gross = [];
        $net = [];
        $items = array_values($order->items->all());

        foreach ($items as $item) {
            $sum = $item->total !== null
                ? Money::fromRubles($item->total)
                : Money::fromRubles($item->price ?? '0') * $item->qty;
            $known = Money::fromRubles($item->promo_discount ?? '0') + Money::fromRubles($item->auto_discount) + Money::fromRubles($item->points_discount ?? '0');
            $gross[] = $sum;
            $net[] = max(0, $sum - $known);
        }

        $delivery = Money::fromRubles($order->delivery_price ?? '0');

        if ($delivery > 0) {
            $gross[] = $delivery;
            $net[] = $delivery;
        }

        if ($net === []) {
            return ['lines' => [], 'total' => $order->total === null ? 0 : Money::fromRubles($order->total)];
        }

        $target = $order->total === null ? array_sum($net) : Money::fromRubles($order->total);
        $other = array_sum($net) - $target;

        if ($other > 0) {
            foreach ($this->split($other, $net) as $i => $share) {
                $net[$i] -= $share;
            }
        } elseif ($other < 0) {
            $net[0] -= $other;
            $gross[0] -= $other;
        }

        $certificate = $fullTotal ? 0 : min(Money::fromRubles($order->certificate_amount ?? '0'), $target);
        $paid = $certificate > 0 ? $this->split($certificate, $net) : array_fill(0, count($net), 0);
        $lines = [];

        foreach ($net as $i => $left) {
            $item = $items[$i] ?? null;
            $total = $left - $paid[$i];
            $discount = $gross[$i] - $left;

            if ($item === null) {
                $lines[] = [
                    'sku' => '', 'name' => __('integrations.exchange.orders.delivery'), 'unit' => '', 'qty' => 1,
                    'price' => $gross[$i], 'total' => $total, 'discount' => $discount, 'certificate' => $paid[$i], 'service' => true,
                ];

                continue;
            }

            if ($parts && $item->is_bundle && $item->components->isNotEmpty()) {
                array_push($lines, ...$this->components($item, $total, $discount, $paid[$i]));

                continue;
            }

            $lines[] = [
                'sku' => $item->sku, 'name' => $item->displayName(), 'unit' => $item->unit, 'qty' => $item->qty,
                'price' => Money::fromRubles($item->price ?? '0'), 'total' => $total, 'discount' => $discount, 'certificate' => $paid[$i], 'service' => false,
            ];
        }

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'total'))];
    }

    /**
     * Largest remainder: shares of `$amount` in proportion to the weights, adding up to it exactly and, while the amount
     * is not above the sum of the weights, never above its weight.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public function split(int $amount, array $weights): array
    {
        $sum = array_sum($weights);

        if ($sum <= 0) {
            return array_map(fn (int $i): int => $i === 0 ? $amount : 0, array_keys($weights));
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $i => $weight) {
            // bcmath: the product of two amounts does not fit 64 bits.
            $product = bcmul((string) $amount, (string) $weight);
            $shares[$i] = (int) bcdiv($product, (string) $sum, 0);
            $remainders[$i] = (int) bcmod($product, (string) $sum);
        }

        $rest = $amount - array_sum($shares);
        // Stable: equal remainders keep the order of the lines.
        arsort($remainders);

        foreach (array_keys($remainders) as $i) {
            if ($rest <= 0) {
                break;
            }

            $shares[$i]++;
            $rest--;
        }

        return $shares;
    }

    /**
     * @return list<Line>
     */
    private function components(OrderItem $item, int $total, int $discount, int $certificate): array
    {
        $components = array_values($item->components->all());
        $weights = array_map(fn (OrderItemComponent $part): int => Money::fromRubles($part->amount), $components);
        $totals = $this->split($total, $weights);
        $discounts = $this->split($discount, $weights);
        $paid = $this->split($certificate, $weights);
        $lines = [];

        foreach ($components as $i => $part) {
            $gross = $totals[$i] + $discounts[$i] + $paid[$i];
            $lines[] = [
                'sku' => $part->sku, 'name' => $part->displayName(), 'unit' => $part->unit, 'qty' => $part->qty,
                // The unit price of a part is for information: the line sums are exact.
                'price' => intdiv(2 * $gross + max(1, $part->qty), 2 * max(1, $part->qty)),
                'total' => $totals[$i], 'discount' => $discounts[$i], 'certificate' => $paid[$i], 'service' => false,
            ];
        }

        return $lines;
    }
}
