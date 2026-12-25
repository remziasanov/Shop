<?php

declare(strict_types=1);

namespace App\Enums;

/** BN-06: why a bundle cannot be sold (staff only; the buyer sees «Нет в наличии»). */
enum BundleIssue: string
{
    case Empty = 'empty';
    case ComponentInactive = 'component_inactive';
    case ComponentDeleted = 'component_deleted';
    case ComponentRequest = 'component_request';
    case ComponentVariants = 'component_variants';
    case Age = 'age';

    public function label(): string
    {
        return __('bundles.issues.'.$this->value);
    }
}
