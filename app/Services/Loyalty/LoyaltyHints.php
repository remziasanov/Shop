<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\CompanyPointsMode;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use App\Settings\B2bSettings;
use App\Settings\LoyaltySettings;
use App\Support\Money;

/**
 * LP-29: «+62 балла за покупку» and «За заказ будет начислено N баллов». Calculated from the settings and an already
 * loaded group: no query of their own (the order estimate reads the group snapshot of one order).
 */
final class LoyaltyHints
{
    public function __construct(
        private readonly LoyaltyFeatures $features,
        private readonly LoyaltySettings $settings,
    ) {}

    /** The product card line for one unit at this price; null when there is nothing to say. */
    public function card(?int $priceKopecks, CustomerGroup $group): ?string
    {
        if ($priceKopecks === null || ! $this->features->hints()) {
            return null;
        }

        $points = $this->points($priceKopecks, $group);

        return $points === 0 ? null : trans_choice('loyalty.order.card_hint', $points, ['count' => $points]);
    }

    /**
     * The estimate of the cart and the checkout page. A guest earns nothing.
     *
     * @param  int  $goods  the goods after all discounts, points included, kopecks
     */
    public function estimate(?Customer $customer, CustomerGroup $group, int $goods, int $total = 0, int $certificate = 0): ?string
    {
        if (! $this->features->hints() || ! LoyaltyFeatures::mayTakePart($customer)) {
            return null;
        }

        // CO-05: nothing is promised for a purchase of a company that takes no points.
        if ($customer !== null && $customer->in_companies && app(CompanyAccess::class)->pointsBlocked($customer)) {
            return null;
        }

        if ($certificate > 0 && ! $this->settings->points_accrue_on_certificate) {
            $goods = LoyaltyCalculator::certificateBase($goods, $total, $certificate);
        }

        return $this->line($this->points($goods, $group));
    }

    /** «Спасибо»: the estimate of a placed order by the current rules; null for a guest, a reservation or an inquiry. */
    public function forOrder(Order $order): ?string
    {
        if (! $this->features->hints() || $order->customer_id === null || $order->points_accrued_at !== null || $order->total === null) {
            return null;
        }

        if ($order->customer_company_id !== null && app(B2bSettings::class)->company_points === CompanyPointsMode::None) {
            return null;
        }

        $group = $order->customer_group_id === null ? null : CustomerGroup::query()->find($order->customer_group_id);
        $goods = Money::fromRubles((string) $order->items_total) - Money::fromRubles($order->auto_discount) - Money::fromRubles($order->promo_discount)
            - Money::fromRubles((string) $order->manual_discount) - Money::fromRubles($order->points_discount ?? '0');

        if (! $this->settings->points_accrue_on_certificate) {
            $goods = LoyaltyCalculator::certificateBase($goods, Money::fromRubles($order->total), Money::fromRubles($order->certificate_amount ?? '0'));
        }

        return $goods < $this->settings->points_min_order * 100 ? null
            : $this->line(LoyaltyCalculator::accrual($goods, LoyaltyCalculator::hundredths($this->settings->points_accrual_percent), LoyaltyFeatures::multiplier($group)));
    }

    private function points(int $kopecks, CustomerGroup $group): int
    {
        if ($kopecks < $this->settings->points_min_order * 100) {
            return 0;
        }

        return LoyaltyCalculator::accrual($kopecks, LoyaltyCalculator::hundredths($this->settings->points_accrual_percent), LoyaltyFeatures::multiplier($group));
    }

    private function line(int $points): ?string
    {
        return $points === 0 ? null : trans_choice('loyalty.order.will_accrue', $points, ['count' => $points]);
    }
}
