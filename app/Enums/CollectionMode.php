<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a collection is filled (CL-02).
 */
enum CollectionMode: string
{
    case Manual = 'manual';
    case Rules = 'rules';

    public function label(): string
    {
        return __('blocks.enums.collection_mode.'.$this->value);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
