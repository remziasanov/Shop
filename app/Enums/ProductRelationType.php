<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kind of a manual link between products (RL-02).
 */
enum ProductRelationType: string
{
    case BoughtTogether = 'bought_together';
    case Similar = 'similar';

    public function label(): string
    {
        return __('related.types.'.$this->value);
    }
}
