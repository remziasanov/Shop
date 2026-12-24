<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IV-02: what posting does with the positions nobody counted.
 */
enum StocktakeUncounted: string
{
    case Skip = 'skip';
    case Zero = 'zero';

    public function label(): string
    {
        return __('stocktaking.uncounted.'.$this->value);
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
