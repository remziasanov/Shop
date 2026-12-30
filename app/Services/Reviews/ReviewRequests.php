<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\CustomerTelegramEvent;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReviewRequestConsent;
use App\Jobs\SendReviewRequest;
use App\Mail\ReviewRequestMail;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReviewRequestOptout;
use App\Models\TelegramAccount;
use App\Services\Customers\EmailNormalizer;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\ReviewSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * RV-26…RV-28: the reminder «rate your purchase», once per order. The sweep claims orders and queues one job each;
 * the job re-checks everything and sends. No prices, discounts or promo codes are in the message.
 */
final class ReviewRequests
{
    public const BATCH = 100;

    public const MAX_AGE_DAYS = 60;

    public const MAX_PRODUCTS = 5;

    public const FIRST_HOUR = 10;

    public const LAST_HOUR = 20;

    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly ReviewOrderPage $orderPage,
    ) {}

    public function active(): bool
    {
        return $this->settings->enabled && $this->settings->requests_enabled;
    }

    /**
     * @return int orders claimed and queued
     */
    public function sweep(): int
    {
        $now = CarbonImmutable::now((string) config('app.timezone'));

        if (! $this->active() || $now->hour < self::FIRST_HOUR || $now->hour > self::LAST_HOUR
            || ($now->hour === self::LAST_HOUR && $now->minute > 0)) {
            return 0;
        }

        $from = CarbonImmutable::now()->subDays(self::MAX_AGE_DAYS);

        if ($this->settings->requests_since !== null) {
            $since = CarbonImmutable::parse($this->settings->requests_since);
            $from = $since->greaterThan($from) ? $since->setTimezone((string) config('app.timezone')) : $from;
        }

        $ids = Order::query()
            ->whereNull('review_request_sent_at')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$from, CarbonImmutable::now()->subDays(max(1, min(self::MAX_AGE_DAYS, $this->settings->request_days)))])
            ->where('status', OrderStatus::Completed->value)
            ->whereIn('type', [OrderType::Order->value, OrderType::Reservation->value])
            ->orderBy('completed_at')
            ->limit(self::BATCH)
            ->pluck('id');

        $queued = 0;

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$queued): void {
                // RV-28: claimed once; a parallel run gets nothing. No `updated_at`, the order was not edited.
                $claimed = DB::table('orders')->where('id', $id)->whereNull('review_request_sent_at')->update(['review_request_sent_at' => now()]);

                if ($claimed === 1) {
                    SendReviewRequest::dispatch((int) $id)->beforeCommit();
                    $queued++;
                }
            });
        }

        return $queued;
    }

    /** The job: the conditions again, then the channels. */
    public function send(int $orderId): void
    {
        $order = Order::query()->find($orderId);

        if (! $this->active() || $order === null || ! $this->orderPage->rateable($order)) {
            return;
        }

        $customer = $order->customer_id === null ? null : Customer::query()->find($order->customer_id);

        if ($customer !== null && ($customer->is_blocked || $customer->anonymized_at !== null)) {
            return;
        }

        if (! $this->allowed($order, $customer)) {
            return;
        }

        $products = $this->orderPage->openProducts($order)->take(self::MAX_PRODUCTS);

        if ($products->isEmpty()) {
            return;
        }

        $links = $this->links($order, $customer, $products);

        // Telegram first: its message row is unique per order, so a retry of a failed mail does not repeat it.
        if ($this->settings->request_telegram) {
            $notifier = app(CustomerTelegramNotifier::class);

            if ($notifier->isActive(CustomerTelegramEvent::ReviewRequest)) {
                $notifier->reviewRequest($order, $links);
            }
        }

        if ($this->settings->request_mail && filled($order->customer_email)) {
            Mail::to((string) $order->customer_email)->send(new ReviewRequestMail($order, $links));
        }
    }

    /**
     * RV-27: the cabinet choice wins over the order; a refusal stops every mode; a manual order needs its own tick.
     */
    public function allowed(Order $order, ?Customer $customer): bool
    {
        // An order placed without signing in still belongs to the account of its address for a refusal and a block.
        if ($customer === null && $order->customer_id === null) {
            $owner = $this->accountOfEmail($order->customer_email);

            if ($owner !== null && ($owner->review_requests === false || $owner->is_blocked || $owner->anonymized_at !== null)) {
                return false;
            }
        }

        if ($customer?->review_requests === false) {
            return false;
        }

        if ($customer?->review_requests === true) {
            return true;
        }

        $keys = $this->refusalKeys($order);

        if ($keys !== [] && ReviewRequestOptout::query()->whereIn('email_key', $keys)->exists()) {
            return false;
        }

        if ($order->review_request_allowed) {
            return true;
        }

        return $this->settings->request_consent === ReviewRequestConsent::OptOut && $order->created_by_user_id === null;
    }

    /**
     * RV-27: the refusal of the link. A guest is remembered by the e-mail; without one by the Telegram account the
     * reminder went to and by the phone.
     *
     * @return bool false when there was nothing to remember the refusal by
     */
    public function refuse(Order $order): bool
    {
        $customer = $this->customerOf($order);

        if ($customer !== null) {
            $customer->forceFill(['review_requests' => false])->save();
            $this->remember([ReviewKeys::email($customer->email), ReviewKeys::email($order->customer_email)]);

            return true;
        }

        $email = ReviewKeys::email($order->customer_email);
        $keys = $email !== null ? [$email] : [$this->telegramKey($order), ReviewKeys::phone($order->customer_phone)];

        return $this->remember($keys);
    }

    public function accept(Order $order): void
    {
        $customer = $this->customerOf($order);

        if ($customer !== null) {
            $customer->forceFill(['review_requests' => true])->save();
        }

        $this->forget([...$this->refusalKeys($order), ReviewKeys::email($customer?->email)]);
    }

    /**
     * The cabinet switch (RV-22); a refusal also covers later orders placed without signing in. Switching on also takes
     * back the refusals of the guest orders — but only under the contacts the account has proved (D-258): anyone can
     * type another person's address or number.
     */
    public function setCustomerChoice(Customer $customer, bool $on): void
    {
        $customer->forceFill(['review_requests' => $on])->save();

        // Only a proved address is written or erased, so that «off» and «on» undo each other. An unproved one needs no
        // key of its own: the account's «off» already answers for guest orders under it.
        $email = $customer->hasVerifiedEmail() ? ReviewKeys::email($customer->email) : null;

        if (! $on) {
            $this->remember([$email]);

            return;
        }

        $telegram = $customer->telegramAccount;
        $this->forget([
            $email,
            $customer->phone_verified_at !== null ? ReviewKeys::phone($customer->phone) : null,
            $telegram === null ? null : ReviewKeys::telegram($telegram->telegram_user_id),
        ]);
    }

    /**
     * @return list<string> every key a refusal of this order's buyer may be stored under
     */
    private function refusalKeys(Order $order): array
    {
        return array_values(array_filter([
            ReviewKeys::email($order->customer_email),
            $this->telegramKey($order),
            ReviewKeys::phone($order->customer_phone),
        ]));
    }

    private function telegramKey(Order $order): ?string
    {
        $account = $order->telegram_account_id === null ? null : TelegramAccount::query()->find($order->telegram_account_id);

        return $account === null ? null : ReviewKeys::telegram($account->telegram_user_id);
    }

    /**
     * @param  list<string|null>  $keys
     */
    private function remember(array $keys): bool
    {
        $keys = array_unique(array_filter($keys));

        foreach ($keys as $key) {
            try {
                ReviewRequestOptout::query()->firstOrCreate(['email_key' => $key]);
            } catch (UniqueConstraintViolationException) {
                // Refused already.
            }
        }

        return $keys !== [];
    }

    /**
     * @param  list<string|null>  $keys
     */
    private function forget(array $keys): void
    {
        ReviewRequestOptout::query()->whereIn('email_key', array_values(array_filter($keys)))->delete();
    }

    private function accountOfEmail(?string $email): ?Customer
    {
        $email = EmailNormalizer::normalize($email);

        return $email === null ? null : Customer::query()->where('email', $email)->first();
    }

    private function customerOf(Order $order): ?Customer
    {
        $customer = $order->customer_id === null ? null : Customer::query()->find($order->customer_id);

        return $customer !== null && $customer->anonymized_at === null ? $customer : null;
    }

    /**
     * A customer goes to the reviews block of the product, a guest to the signed page of the order.
     *
     * @param  Collection<int, Product>  $products
     * @return list<array{name: string, url: string, image: string|null}>
     */
    private function links(Order $order, ?Customer $customer, Collection $products): array
    {
        $signed = $customer !== null && $customer->canSignIn() ? null : ReviewLinks::order($order);

        return array_values($products->map(fn (Product $product): array => [
            'name' => Str::limit($product->name, 100),
            'url' => $signed ?? ReviewLinks::product($product),
            'image' => $product->mainImage === null ? null : url($product->mainImage->urlSmall()),
        ])->all());
    }
}
