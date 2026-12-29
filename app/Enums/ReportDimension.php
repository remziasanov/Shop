<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RP-06: the cuts of the daily sales aggregates (`report_daily_sales.dimension`).
 */
enum ReportDimension: string
{
    case Total = 'total';
    case Channel = 'channel';
    case Source = 'source';
    case Campaign = 'campaign';
    case Group = 'group';
    case Promo = 'promo';
    case Manager = 'manager';
    case Payment = 'payment';
    case CustomerKind = 'customer_kind';
    /** CP-10: the lines sold at contract prices, by the name of the price list (sales only). */
    case PriceSource = 'price_source';
    /** RT-15: returns only, by the reason of the return. */
    case ReturnReason = 'return_reason';

    public function label(): string
    {
        return __('order_desk.dimension.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
