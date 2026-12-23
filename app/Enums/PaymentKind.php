<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * PS-02: an operation of the payment journal.
 */
enum PaymentKind: string
{
    case Payment = 'payment';
    case Refund = 'refund';

    public function label(): string
    {
        return __('payments.kind.'.$this->value);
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
