<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RP-21: the admin tables that have saved views.
 */
enum AdminTable: string
{
    case Orders = 'orders';
    case Products = 'products';

    public function label(): string
    {
        return __('order_desk.table.'.$this->value);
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
