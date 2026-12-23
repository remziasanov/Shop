<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RP-02: which orders count as a sale in the reports (bought reservations always count).
 */
enum ReportSaleMode: string
{
    case Placed = 'placed';
    case Confirmed = 'confirmed';
    case Completed = 'completed';

    public function label(): string
    {
        return __('order_desk.sale_mode.'.$this->value);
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
