<?php

declare(strict_types=1);

namespace App\Enums;

/** BN-61: the variant whose price counts in the sum of a bundle with choosable rows. */
enum BundleChoiceBase: string
{
    case Min = 'min';
    case Max = 'max';

    public function label(): string
    {
        return __('bundles.choice.bases.'.$this->value);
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
