<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * DO-07: how the consent to process personal data was given; `form` is the storefront checkbox.
 */
enum ConsentSource: string
{
    case Form = 'form';
    case Verbal = 'verbal';
    case Messenger = 'messenger';
    case InPerson = 'in_person';

    public function label(): string
    {
        return __('order_desk.consent_source.'.$this->value);
    }

    /**
     * The ways a staff member may choose for a manual order.
     *
     * @return array<string, string>
     */
    public static function staffOptions(): array
    {
        return array_diff_key(self::options(), [self::Form->value => true]);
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
