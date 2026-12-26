<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Services\Promo\PromoBatchGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * LP-37, LP-40: the personal code and link, who may invite and what a visit of a link does. The code is not a secret
 * and gives no discount; an unknown code, a referrer who may not invite and one's own link all do nothing.
 */
final class ReferralLinks
{
    public const CODE_LENGTH = 8;

    public function __construct(
        private readonly ReferralFeatures $features,
        private readonly ReferralAttribution $attribution,
    ) {}

    /**
     * A customer with a confirmed e-mail and phone, not blocked, of a group that takes part in points. Without
     * `$withPhone` the answer is «may invite once the phone is verified».
     */
    public function mayInvite(Customer $customer, ?CustomerGroup $group = null, bool $withPhone = true): bool
    {
        return $customer->email_verified_at !== null && ! $customer->is_blocked && $customer->anonymized_at === null
            && (! $withPhone || $customer->phone_verified_at !== null)
            && LoyaltyFeatures::multiplier($group ?? $customer->effectiveGroup()) > 0;
    }

    /** Creates the code on the first opening of the block; null for a customer who may not invite. */
    public function code(Customer $customer, CustomerGroup $group): ?string
    {
        if (! $this->features->enabled() || ! $this->mayInvite($customer, $group)) {
            return null;
        }

        if ($customer->referral_code !== null) {
            return $customer->referral_code;
        }

        $alphabet = PromoBatchGenerator::ALPHABET;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = '';

            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            try {
                Customer::query()->whereKey($customer->id)->whereNull('referral_code')->toBase()->update(['referral_code' => $code]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            // A parallel request may have written another code first: the stored one counts.
            $stored = (string) Customer::query()->whereKey($customer->id)->value('referral_code');
            $customer->setAttribute('referral_code', $stored);
            $customer->syncOriginalAttribute('referral_code');

            return $stored;
        }

        throw new RuntimeException('No free referral code after several attempts.');
    }

    /** LP-37: the visit of a link (`/r/{code}` or the Mini App parameter). */
    public function accept(Request $request, string $code): void
    {
        if (! $this->features->enabled()) {
            return;
        }

        $code = strtoupper($code);

        if (preg_match('/^['.PromoBatchGenerator::ALPHABET.']{'.self::CODE_LENGTH.'}$/', $code) !== 1) {
            return;
        }

        $referrer = Customer::query()->where('referral_code', $code)->first();

        if ($referrer === null || ! $this->mayInvite($referrer)) {
            return;
        }

        if (Auth::guard('customer')->id() === $referrer->id) {
            return;
        }

        $this->attribution->remember($request, $referrer->id);
    }
}
