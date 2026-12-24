<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Models\Customer;
use App\Models\Order;
use App\Services\Customers\EmailNormalizer;

/**
 * The author of a new review: a signed-in customer, or a guest proven by a signed order link or a confirmed contact.
 */
final readonly class ReviewAuthor
{
    private function __construct(
        public ?Customer $customer,
        public ?Order $order,
        public string $key,
        public string $name,
        public ?string $email,
        public bool $guest,
    ) {}

    public static function customer(Customer $customer, ?Order $order = null): self
    {
        return new self($customer, $order, ReviewKeys::customer($customer), $customer->name, null, false);
    }

    /** RV-04: the buyer of the order (or the account the order belongs to); null when the order has no contact. */
    public static function ofOrder(Order $order): ?self
    {
        $customer = $order->customer_id === null ? null : Customer::query()->find($order->customer_id);

        if ($customer !== null) {
            return $customer->is_blocked || $customer->anonymized_at !== null ? null : self::customer($customer, $order);
        }

        // RV-02: the guest order of a blocked or deleted account's address gives no right either.
        if (self::barredEmail($order->customer_email)) {
            return null;
        }

        $key = ReviewKeys::email($order->customer_email) ?? ReviewKeys::phone($order->customer_phone);

        return $key === null ? null : new self(null, $order, $key, $order->customer_name, $order->customer_email, true);
    }

    /** Whether the address belongs to a blocked or anonymized account. */
    public static function barredEmail(?string $email): bool
    {
        $email = EmailNormalizer::normalize($email);

        return $email !== null && Customer::query()->where('email', $email)
            ->where(fn ($query) => $query->where('is_blocked', true)->orWhereNotNull('anonymized_at'))->exists();
    }

    /** RV-05: a confirmed e-mail or phone. */
    public static function guest(string $name, ?string $email, ?string $phone): ?self
    {
        $key = $email !== null ? ReviewKeys::email($email) : ReviewKeys::phone($phone);

        return $key === null ? null : new self(null, null, $key, $name, $email, true);
    }
}
