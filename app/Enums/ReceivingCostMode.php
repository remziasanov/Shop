<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RC-07: how a posted receipt sets the purchase price.
 */
enum ReceivingCostMode: string
{
    case Last = 'last';
    case Average = 'average';

    public function label(): string
    {
        return __('receiving.cost_mode.'.$this->value);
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
