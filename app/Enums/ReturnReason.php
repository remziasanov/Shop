<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RT-03: why the buyer returns goods.
 */
enum ReturnReason: string
{
    case NotSuitable = 'not_suitable';
    case Defect = 'defect';
    case WrongItem = 'wrong_item';
    case Damaged = 'damaged';
    case Other = 'other';

    public function label(): string
    {
        return __('returns.reasons.'.$this->value);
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
