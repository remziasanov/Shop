<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RT-04: what happens to a returned position: back to stock or written off.
 */
enum ReturnDisposition: string
{
    case Restock = 'restock';
    case WriteOff = 'write_off';

    public function label(): string
    {
        return __('returns.dispositions.'.$this->value);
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
