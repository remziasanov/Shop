<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Models\Customer;
use App\Models\Review;
use App\Services\Customers\OrderLinker;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * RV-05: the guest reviews written with a confirmed address move to the account that confirms it (next to
 * {@see OrderLinker}). A product the account already reviewed keeps its guest review unlinked.
 */
final class ReviewLinker
{
    public function link(Customer $customer): int
    {
        $key = ReviewKeys::email($customer->email);

        if ($key === null || ! $customer->hasVerifiedEmail() || $customer->anonymized_at !== null) {
            return 0;
        }

        $own = ReviewKeys::customer($customer);
        $linked = 0;

        foreach (Review::query()->where('author_key', $key)->whereNull('customer_id')->orderBy('id')->get() as $review) {
            if (Review::query()->where('product_id', $review->product_id)->where('author_key', $own)->exists()) {
                continue;
            }

            try {
                $review->forceFill(['customer_id' => $customer->id, 'author_key' => $own, 'notify_email' => null])->save();
                $linked++;
            } catch (UniqueConstraintViolationException) {
                // A review of the account appeared meanwhile: the guest one stays unlinked.
            }
        }

        return $linked;
    }
}
