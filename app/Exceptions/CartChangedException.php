<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Checkout found that prices, availability or stock changed since the items were added (SF-46, PR-07).
 * No order was created; the cart was already updated to the new state.
 */
final class CartChangedException extends SalesException
{
    /**
     * @param  list<string>  $reasons  Russian, human readable
     * @param  list<int>  $shortages  MR-07: ids of the cart rows a reservation could not hold in full (offered «Уменьшить до доступного»)
     * @param  bool  $certificate  GC-14: only the payment with a certificate changed; the buyer stays on the checkout page
     * @param  bool  $points  LP-15: only the points changed; the buyer stays on the checkout page
     */
    public function __construct(public readonly array $reasons, public readonly array $shortages = [], public readonly bool $certificate = false, public readonly bool $points = false)
    {
        parent::__construct(__('sales.checkout.changed_intro'));
    }
}
