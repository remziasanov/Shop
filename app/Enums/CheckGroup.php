<?php

declare(strict_types=1);

namespace App\Enums;

/** The groups of the rows of the «Состояние» page (HN-13), in the order they are shown. */
enum CheckGroup: string
{
    case Server = 'server';
    case Shop = 'shop';
    case Features = 'features';

    public function label(): string
    {
        return __('system.groups.'.$this->value);
    }
}
