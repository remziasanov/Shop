<?php

declare(strict_types=1);

namespace App\Enums;

/** BN-57: whether the buyer picks the variant of a composition row. */
enum BundleChoiceMode: string
{
    /** A fixed row: the product or one variant of it. */
    case None = 'none';
    /** Any active variant of the card. */
    case Any = 'any';
    /** Only the listed variants of the card. */
    case List = 'list';

    public function label(): string
    {
        return __('bundles.choice.modes.'.$this->value);
    }

    public function isOpen(): bool
    {
        return $this !== self::None;
    }
}
