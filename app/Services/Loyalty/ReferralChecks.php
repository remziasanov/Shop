<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Support\ClientIpKey;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * LP-41: the hard refusals and the soft signs of an invitation, all from data the shop holds already. Only the names
 * of the signs are stored; addresses and IPs are never copied. No device fingerprint.
 */
final class ReferralChecks
{
    public const SAME_IP = 'same_ip';

    public const SAME_ADDRESS = 'same_address';

    public const GIFT_PAID = 'gift_paid';

    /** How many of the referrer's latest requests are compared. */
    private const REFERRER_ORDERS = 10;

    public function __construct(private readonly ReferralPhoneHash $hash) {}

    public function samePhone(Customer $referrer, Customer $friend): bool
    {
        $phone = $friend->phone === null ? null : PhoneVerificationService::canonical($friend->phone);

        return $phone !== null && $referrer->phone !== null && PhoneVerificationService::canonical($referrer->phone) === $phone;
    }

    /** The friend's number is verified on another account, or has earned a bonus of another invitation already. */
    public function phoneReused(Customer $friend, ?int $referralId): bool
    {
        $phone = $friend->phone === null ? null : PhoneVerificationService::canonical($friend->phone);

        if ($phone === null) {
            return false;
        }

        if (Customer::query()->whereKeyNot($friend->id)->where('phone', $phone)->whereNotNull('phone_verified_at')->exists()) {
            return true;
        }

        return LoyaltyReferral::query()->where('friend_phone_hash', $this->hash->make($phone))
            ->when($referralId !== null, fn ($query) => $query->where('id', '!=', $referralId))
            ->exists();
    }

    /** Requests with the friend's e-mail or phone placed before the registration (guest ones or another account's). */
    public function existingCustomer(Customer $friend, CarbonInterface $registeredAt): bool
    {
        $phone = $friend->phone === null ? null : PhoneVerificationService::canonical($friend->phone);

        return Order::withTrashed()
            ->where('created_at', '<', $registeredAt)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->where(function ($query) use ($friend, $phone): void {
                $query->where('customer_email', $friend->email);

                if ($phone !== null) {
                    $query->orWhere('customer_phone', $phone);
                }
            })
            ->exists();
    }

    /**
     * The soft signs; `$order` is the friend's first completed order when there is one.
     *
     * @return list<string>
     */
    public function flags(Customer $referrer, Customer $friend, ?Order $order): array
    {
        $recent = Order::withTrashed()->where('customer_id', $referrer->id)->orderByDesc('id')->limit(self::REFERRER_ORDERS)
            ->get(['id', 'consent_ip', 'delivery_address']);
        $flags = [];

        $friendIps = self::ips([$friend->consent_ip, $order?->consent_ip]);
        $referrerIps = self::ips([$referrer->consent_ip, ...$recent->pluck('consent_ip')->all()]);

        if (array_intersect($friendIps, $referrerIps) !== []) {
            $flags[] = self::SAME_IP;
        }

        if ($order !== null) {
            $address = self::address($order->delivery_address);

            if ($address !== '' && $recent->contains(fn (Order $row): bool => self::address($row->delivery_address) === $address)) {
                $flags[] = self::SAME_ADDRESS;
            }

            if ($this->paidByGift($order)) {
                $flags[] = self::GIFT_PAID;
            }
        }

        return $flags;
    }

    /** 90 % and more of the goods and delivery paid with a certificate or points. */
    private function paidByGift(Order $order): bool
    {
        $points = Money::fromRubles($order->points_discount ?? '0');
        $certificate = Money::fromRubles($order->certificate_amount ?? '0');
        $gross = Money::fromRubles((string) $order->total) + $points;

        return $gross > 0 && ($points + $certificate) * 10 >= $gross * 9;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private static function ips(array $values): array
    {
        $keys = [];

        foreach ($values as $value) {
            if (is_string($value) && $value !== '' && $value !== CustomerAnonymizer::NO_IP) {
                $keys[] = ClientIpKey::of($value);
            }
        }

        return $keys;
    }

    /** Letters and digits in lower case, so spaces, case and punctuation do not matter. */
    private static function address(?string $address): string
    {
        return $address === null ? '' : (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($address));
    }
}
