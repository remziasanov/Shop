<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The three ready chains (TC-01).
 */
enum TriggerChain: string
{
    case Welcome = 'welcome';
    case Winback = 'winback';
    case Repeat = 'repeat';

    public function label(): string
    {
        return __('reengagement.chains.'.$this->value);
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
