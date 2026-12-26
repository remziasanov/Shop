<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * BT-02, BT-12: what a target of a discount rule is. `scope` is what the rule acts on (the main products of a
 * «Купите вместе» rule), `companion` is a product that gets the discount of such a rule.
 */
enum DiscountTargetRole: string
{
    case Scope = 'scope';
    case Companion = 'companion';
}
