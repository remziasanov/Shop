<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Support\Money;

/**
 * Short Russian descriptions of rules for hints and the admin list (templates in lang/ru/discounts.php).
 */
final class DiscountTexts
{
    /** «10», «10,5» from hundredths of a percent. */
    public static function percent(int $hundredths): string
    {
        $fraction = $hundredths % 100;

        return intdiv($hundredths, 100).($fraction === 0 ? '' : ','.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0'));
    }

    public static function ordinal(int $number): string
    {
        $words = __('discounts.ordinals');

        return is_array($words) && isset($words[$number]) ? (string) $words[$number] : __('discounts.ordinal_other', ['n' => $number]);
    }

    /** «2+1», «3-й −50 %». */
    public static function nth(DiscountRuleData $rule): string
    {
        $n = (int) $rule->buyQty;

        return $rule->value >= 10000 ? $n.'+1' : __('discounts.short.nth', ['n' => $n + 1, 'percent' => self::percent($rule->value)]);
    }

    /** What the buyer gets: «скидку 10 %», «скидку 300 ₽». */
    public static function reward(DiscountRuleData $rule): string
    {
        return match ($rule->type) {
            DiscountRuleType::Percent => __('discounts.reward.percent', ['percent' => self::percent($rule->value)]),
            DiscountRuleType::Fixed => __('discounts.reward.fixed', ['amount' => Money::format($rule->value)]),
            DiscountRuleType::NthItem => __('discounts.reward.nth', ['short' => self::nth($rule)]),
            DiscountRuleType::Together => __('discounts.reward.percent', ['percent' => self::percent($rule->value)]),
        };
    }

    /** The value in the admin list and the preview: «−10 %», «−300 ₽», «2+1». */
    public static function short(DiscountRuleData $rule): string
    {
        return match ($rule->type) {
            DiscountRuleType::Percent => '−'.self::percent($rule->value).' %',
            DiscountRuleType::Fixed => '−'.Money::format($rule->value),
            DiscountRuleType::NthItem => self::nth($rule),
            DiscountRuleType::Together => __('discounts.short.together', ['percent' => self::percent($rule->value)]),
        };
    }

    /**
     * DS-16: the line under the price of a product, built from the type and the conditions.
     */
    public static function productLine(DiscountRuleData $rule): string
    {
        $min = $rule->minSubtotal !== null && $rule->minSubtotal > 0 ? Money::format($rule->minSubtotal) : null;
        $qty = $rule->minQty !== null && $rule->minQty > 1 ? $rule->minQty : null;

        if ($rule->type === DiscountRuleType::NthItem) {
            $line = __($rule->value >= 10000 ? 'discounts.product.nth_free' : 'discounts.product.nth', [
                'short' => self::nth($rule),
                'nth' => self::ordinal((int) $rule->buyQty + 1),
                'percent' => self::percent($rule->value),
            ]);
        } else {
            $value = $rule->type === DiscountRuleType::Fixed ? Money::format($rule->value) : self::percent($rule->value).' %';
            $line = match (true) {
                $qty !== null => __($rule->type === DiscountRuleType::Percent ? 'discounts.product.qty_percent' : 'discounts.product.qty_fixed', ['qty' => $qty, 'value' => $value]),
                default => __($rule->type === DiscountRuleType::Percent ? 'discounts.product.percent' : 'discounts.product.fixed', ['value' => $value]),
            };
        }

        if ($min !== null) {
            $line .= __('discounts.product.from_sum', ['sum' => $min]);
        }

        if ($rule->endsAt !== null) {
            $end = now()->setTimestamp($rule->endsAt)->setTimezone((string) config('app.timezone'));
            $line .= __('discounts.product.until', ['date' => $end->format($end->year === now()->year ? 'd.m' : 'd.m.Y')]);
        }

        return $line;
    }
}
