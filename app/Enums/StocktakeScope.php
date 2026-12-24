<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IV-02: which units a stocktake covers.
 */
enum StocktakeScope: string
{
    case All = 'all';
    case Categories = 'categories';
    case File = 'file';

    public function label(): string
    {
        return __('stocktaking.scope.'.$this->value);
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
