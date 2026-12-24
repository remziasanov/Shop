<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RT-07: the return axis of an order (`orders.return_state`), independent of its status.
 */
enum ReturnState: string
{
    case None = 'none';
    case Partial = 'partial';
    case Full = 'full';

    public function label(): string
    {
        return __('returns.state.'.$this->value);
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
