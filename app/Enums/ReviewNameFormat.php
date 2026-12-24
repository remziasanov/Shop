<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RV-29: how the author of a review is shown.
 */
enum ReviewNameFormat: string
{
    case Initial = 'initial';
    case FirstName = 'first_name';

    public function label(): string
    {
        return __('reviews.name_format.'.$this->value);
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
