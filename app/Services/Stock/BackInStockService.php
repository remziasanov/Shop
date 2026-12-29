<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\CustomerTelegramEvent;
use App\Enums\SalesMode;
use App\Enums\StockSubscriptionChannel;
use App\Enums\TelegramMessageStatus;
use App\Exceptions\FormGuardException;
use App\Jobs\SendBackInStockNotification;
use App\Mail\BackInStockMail;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Access\CatalogAccess;
use App\Services\Access\ViewerContext;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceResolver;
use App\Services\Sales\AvailabilityService;
use App\Services\Telegram\CustomerTelegramMessageBuilder;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Services\Telegram\CustomerTelegramPreferences;
use App\Services\Variants\VariantLabel;
use App\Settings\CatalogSettings;
use App\Settings\SalesSettings;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use App\Support\Money;
use App\Support\TelegramMode;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Сообщить о поступлении» (BS-01…BS-09, D-221, D-222): subscribing, cancelling and the sweep that sends one message
 * per request. Stock is only read here. Nothing is sent at subscription time.
 *
 * The sweep claims a request (`notified_at` set by a conditional update) before its job is queued, so parallel runs
 * cannot send twice; the job re-checks availability and visibility for the recipient's group and releases the claim when
 * the unit cannot be bought any more.
 */
final class BackInStockService
{
    public const CHUNK = 100;

    public const SWEEP_SECONDS = 40;

    /** BS-05: new requests per hour from one network. */
    public const PER_NETWORK_HOUR = 10;

    /** BS-05: waiting requests per recipient. */
    public const PER_RECIPIENT = 20;

    public function __construct(
        private readonly CatalogSettings $catalog,
        private readonly SalesSettings $sales,
        private readonly ViewerContext $viewer,
        private readonly CatalogAccess $access,
        private readonly AvailabilityService $availability,
        private readonly PriceResolver $prices,
        private readonly CustomerTelegramNotifier $telegram,
        private readonly CustomerTelegramMessageBuilder $builder,
        private readonly CustomerTelegramPreferences $preferences,
        private readonly VariantLabel $labels,
    ) {}

    /**
     * BS-03: the Telegram account the visitor may be messaged on: the Mini App one, else the linked one of the
     * customer. Null when the bot cannot write to it or the event is off (the form then asks for an e-mail).
     */
    public function telegramAccountFor(?Customer $customer): ?TelegramAccount
    {
        if (! $this->telegram->isActive(CustomerTelegramEvent::BackInStock)) {
            return null;
        }

        if ($customer !== null && ! $this->preferences->isEnabled($customer, CustomerTelegramEvent::BackInStock)) {
            return null;
        }

        $accountId = TelegramMode::accountId();
        $account = $accountId !== null ? TelegramAccount::query()->find($accountId) : null;

        // A Mini App account linked to somebody else than the signed-in customer is not theirs.
        if ($account !== null && $customer !== null && $account->customer_id !== null && $account->customer_id !== $customer->id) {
            $account = null;
        }

        $account ??= $customer?->telegramAccount;

        return $account !== null && $account->canMessage() ? $account : null;
    }

    /**
     * Idempotent: a waiting request of the same recipient for the same unit stays as it is; a closed or expired one is
     * replaced by a new one. The caller cannot tell the two apart (BS-02).
     *
     * @throws FormGuardException over a limit of BS-05
     */
    public function subscribe(Product $product, ?ProductVariant $variant, StockSubscriptionChannel $channel, ?Customer $customer, ?string $email, ?TelegramAccount $account, string $ip): void
    {
        // BN-16: nothing to wait for with a bundle.
        if ($product->isBundle()) {
            throw new FormGuardException(__('sales.guard.generic'));
        }

        if ($channel === StockSubscriptionChannel::Telegram) {
            $key = StockSubscription::telegramKey((int) $account?->id);
            $email = null;
        } else {
            $email = (string) ($customer !== null ? $customer->email : $email);
            $key = StockSubscription::emailKey($email);
            $account = null;
        }

        // Both limits are applied before the existing request is looked up: a refusal must not depend on whether the
        // address already waits for this product.
        if (AtomicRateLimiter::hit('stock-subscribe:'.ClientIpKey::of($ip), 3600) > self::PER_NETWORK_HOUR
            || StockSubscription::query()->waiting()->where('recipient_key', $key)->count() >= self::PER_RECIPIENT) {
            throw new FormGuardException(__('sales.guard.generic'));
        }

        $unit = ['product_id' => $product->id, 'variant_key' => $variant->id ?? 0, 'recipient_key' => $key];
        $existing = StockSubscription::query()->where($unit)->first();

        if ($existing !== null) {
            if ($existing->notified_at === null && $existing->expires_at->isFuture()) {
                if ($customer !== null && $existing->customer_id === null) {
                    $existing->update(['customer_id' => $customer->id]);
                }

                return;
            }

            // A new row, so that its Telegram dedupe key is new too.
            $existing->delete();
        }

        try {
            StockSubscription::query()->create([
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'customer_id' => $customer?->id,
                'telegram_account_id' => $account?->id,
                'channel' => $channel,
                'email' => $email,
                'recipient_key' => $key,
                'consent_at' => now(),
                'consent_ip' => mb_substr($ip, 0, 45),
                'expires_at' => now()->addDays($this->catalog->stock_subscription_ttl_days),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A parallel submit of the same form wrote it first.
        }
    }

    /**
     * The requests of a signed-in customer: their own ones, the ones left with their address and the ones of their
     * linked Telegram (CA-28: nobody else's).
     *
     * @return Builder<StockSubscription>
     */
    public function ownedBy(Customer $customer): Builder
    {
        $accountId = $customer->telegramAccount?->id;

        return StockSubscription::query()->where(function (Builder $query) use ($customer, $accountId): void {
            $query->where('customer_id', $customer->id)
                ->orWhere(fn (Builder $q) => $q->whereNull('customer_id')->where('recipient_key', StockSubscription::emailKey($customer->email)));

            if ($accountId !== null) {
                $query->orWhere(fn (Builder $q) => $q->whereNull('customer_id')->where('telegram_account_id', $accountId));
            }
        });
    }

    /**
     * @return list<int> variant keys (0 = a product without variants) of this product the customer waits for
     */
    public function subscribedKeys(Customer $customer, int $productId): array
    {
        return $this->ownedBy($customer)
            ->waiting()
            ->where('product_id', $productId)
            ->pluck('variant_key')
            ->map(fn (mixed $key): int => (int) $key)
            ->values()
            ->all();
    }

    public function cancel(Customer $customer, int $id): bool
    {
        return $this->ownedBy($customer)->whereKey($id)->delete() > 0;
    }

    /**
     * BS-06: claims and queues the waiting requests whose unit is in stock again, oldest first, at most
     * `stock_subscription_run_limit` per run and until the deadline.
     *
     * @param  float|null  $deadline  `microtime(true)` when to stop
     * @return int messages queued
     */
    public function sweep(?float $deadline = null): int
    {
        if (! $this->catalog->stock_subscriptions_enabled) {
            return 0;
        }

        $deadline ??= microtime(true) + self::SWEEP_SECONDS;
        $limit = $this->catalog->stock_subscription_run_limit;
        $queued = 0;
        $lastId = 0;
        $sellable = [];
        $groups = [];

        do {
            $batch = $this->candidates()->where('stock_subscriptions.id', '>', $lastId)->limit(self::CHUNK)->get();
            $groups = $this->loadGroups($batch->map(fn (StockSubscription $s): ?Customer => $this->customerFor($s)), $groups);

            foreach ($batch as $subscription) {
                if ($queued >= $limit || microtime(true) >= $deadline) {
                    return $queued;
                }

                $lastId = $subscription->id;

                try {
                    $group = $this->groupFor($this->customerFor($subscription), $groups);
                    $key = $subscription->product_id.':'.$subscription->variant_key.':'.$group->id;
                    $sellable[$key] ??= $this->asGroup($group, fn (): bool => $this->sellableUnit($subscription) !== null);

                    if (! $sellable[$key] || ! $this->claim($subscription)) {
                        continue;
                    }

                    try {
                        SendBackInStockNotification::dispatch($subscription->id);
                    } catch (Throwable $e) {
                        $this->release($subscription);

                        throw $e;
                    }

                    $queued++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } while ($batch->count() === self::CHUNK);

        return $queued;
    }

    /**
     * BS-07: the work of one job. Sends nothing when the request is gone; returns it to waiting when the unit cannot be
     * bought by the recipient any more.
     */
    public function deliver(int $id): void
    {
        $subscription = StockSubscription::query()->with(['customer', 'telegramAccount.customer'])->find($id);

        if ($subscription === null || $subscription->notified_at === null) {
            return;
        }

        if (! $this->catalog->stock_subscriptions_enabled) {
            $this->release($subscription);

            return;
        }

        $customer = $this->customerFor($subscription);
        $offer = $this->offer($subscription, app(ContractPrices::class)->apply($this->groupFor($customer), $customer));

        if ($offer === null) {
            $this->release($subscription);

            return;
        }

        if ($subscription->channel === StockSubscriptionChannel::Telegram) {
            $account = $subscription->telegramAccount;

            if ($account !== null) {
                $row = $this->telegram->backInStock(
                    $subscription,
                    $account,
                    $customer,
                    fn (): array => [
                        $this->builder->backInStock($offer['name'], $offer['variant'], $offer['price']),
                        $this->builder->productMarkup($offer['productId'], $offer['variantId'], $offer['url']),
                    ],
                );

                if ($row !== null && in_array($row->status, [TelegramMessageStatus::Queued, TelegramMessageStatus::Sent], true)) {
                    return;
                }
            }

            // BS-03: Telegram is not available: a customer gets the letter, a Mini App guest gets nothing.
            if ($customer !== null) {
                $this->mailOnce($subscription, $customer->email, $offer);
            } else {
                StockSubscription::markUndelivered($subscription->id);
            }

            return;
        }

        $email = $customer->email ?? $subscription->email;

        if ($email !== null && $email !== '') {
            $this->mail($subscription, $email, $offer);
        } else {
            StockSubscription::markUndelivered($subscription->id);
        }
    }

    /**
     * BS-03: the delivery job could not send the Telegram message (blocked bot, notifications stopped meanwhile).
     */
    public function telegramUndelivered(TelegramMessage $row): void
    {
        $subscription = StockSubscription::findByMessageKey($row->dedupe_key);

        if ($subscription === null) {
            return;
        }

        $customer = $this->customerFor($subscription);
        $offer = $customer !== null ? $this->offer($subscription, app(ContractPrices::class)->apply($this->groupFor($customer), $customer)) : null;

        if ($customer === null || $offer === null) {
            StockSubscription::markUndelivered($subscription->id);

            return;
        }

        $this->mailOnce($subscription, $customer->email, $offer);
    }

    /**
     * BS-08: closed requests 30 days after the message, waiting ones after their term. In chunks until the deadline.
     */
    public function purge(float $deadline): int
    {
        $deleted = 0;

        do {
            $ids = StockSubscription::query()
                ->where(fn (Builder $q) => $q->where('notified_at', '<', now()->subDays(30))
                    ->orWhere(fn (Builder $inner) => $inner->whereNull('notified_at')->where('expires_at', '<=', now())))
                ->orderBy('id')
                ->limit(1000)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $deleted += StockSubscription::query()->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 1000 && microtime(true) < $deadline);

        return $deleted;
    }

    /**
     * Waiting requests whose unit has stock again (or is no longer counted). One query with joins; the reserved quantity
     * is added to the threshold instead of being subtracted, so unsigned columns never underflow.
     *
     * @return Builder<StockSubscription>
     */
    private function candidates(): Builder
    {
        $counted = $this->sales->stock_tracking && ! $this->sales->allow_backorder;
        $threshold = max(1, $this->catalog->stock_subscription_threshold);
        $inStock = function (\Illuminate\Contracts\Database\Query\Builder $query, string $alias) use ($counted, $threshold): void {
            if ($counted) {
                $query->whereRaw('('.$alias.'.stock_qty is null or '.$alias.'.stock_qty >= '.$alias.'.reserved_qty + ?)', [$threshold]);
            }
        };

        return StockSubscription::query()
            ->select('stock_subscriptions.*')
            ->join('products as p', 'p.id', '=', 'stock_subscriptions.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'stock_subscriptions.variant_id')
            ->with(['customer', 'telegramAccount.customer'])
            ->whereNull('stock_subscriptions.notified_at')
            ->where('stock_subscriptions.expires_at', '>', now())
            ->whereNull('p.deleted_at')
            ->where('p.is_active', true)
            ->where(function (Builder $query) use ($inStock): void {
                $query->where(function (Builder $q) use ($inStock): void {
                    $q->whereNull('stock_subscriptions.variant_id');
                    $inStock($q->getQuery(), 'p');
                })->orWhere(function (Builder $q) use ($inStock): void {
                    $q->whereNotNull('v.id')->whereNull('v.deleted_at')->where('v.is_active', true)->where('p.has_variants', true);
                    $inStock($q->getQuery(), 'v');
                });
            })
            ->orderBy('stock_subscriptions.id');
    }

    private function claim(StockSubscription $subscription): bool
    {
        return StockSubscription::query()->whereKey($subscription->id)->whereNull('notified_at')->update(['notified_at' => now()]) === 1;
    }

    private function release(StockSubscription $subscription): void
    {
        StockSubscription::query()->whereKey($subscription->id)->whereNotNull('notified_at')->update(['notified_at' => null, 'failed_at' => null]);
    }

    /** The customer whose group and cabinet settings apply; null for a guest. */
    private function customerFor(StockSubscription $subscription): ?Customer
    {
        $customer = $subscription->customer_id !== null ? $subscription->customer : $subscription->telegramAccount?->customer;

        return $customer !== null && $customer->anonymized_at === null ? $customer : null;
    }

    /**
     * The recipient's group now: the customer's one (an inactive group is «Розница», CG-16), otherwise «Гость» (also
     * for a blocked account).
     *
     * @param  array<int, CustomerGroup>  $loaded  {@see loadGroups()}
     */
    private function groupFor(?Customer $customer, array $loaded = []): CustomerGroup
    {
        if ($customer === null || ! $customer->canSignIn()) {
            return $this->access->guestGroup();
        }

        $id = $customer->customer_group_id;

        return $loaded[$id] ?? $this->loadGroups([$customer], [])[$id];
    }

    /**
     * The groups of the customers that are not loaded yet, in one query for a whole chunk.
     *
     * @param  iterable<Customer|null>  $customers
     * @param  array<int, CustomerGroup>  $loaded
     * @return array<int, CustomerGroup> by the group id of the customer (the value is «Розница» for an inactive one)
     */
    private function loadGroups(iterable $customers, array $loaded): array
    {
        $missing = [];

        foreach ($customers as $customer) {
            if ($customer !== null && ! isset($loaded[$customer->customer_group_id])) {
                $missing[$customer->customer_group_id] = true;
            }
        }

        if ($missing === []) {
            return $loaded;
        }

        $found = CustomerGroup::query()->withPriceData()->whereKey(array_keys($missing))->get()->keyBy('id');
        $retail = null;

        foreach (array_keys($missing) as $id) {
            $group = $found->get($id);
            $loaded[$id] = $group !== null && $group->is_active ? $group : ($retail ??= CustomerGroup::retail());
        }

        return $loaded;
    }

    /**
     * Runs the callback as the storefront of one group and always drops the group again: the queue worker lives longer
     * than one message.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asGroup(CustomerGroup $group, Closure $callback): mixed
    {
        $this->viewer->actingAs($group);

        try {
            return $callback();
        } finally {
            $this->viewer->actingAs(null);
        }
    }

    /**
     * The unit of a request when the current viewer group sees it, its mode sells it and enough of it is available.
     *
     * @return array{product: Product, variant: ProductVariant|null}|null
     */
    private function sellableUnit(StockSubscription $subscription): ?array
    {
        $product = Product::query()->storefront()->find($subscription->product_id);

        if ($product === null) {
            return null;
        }

        $variant = null;

        if ($subscription->variant_id !== null) {
            $variant = ProductVariant::query()->where('product_id', $product->id)->where('is_active', true)->find($subscription->variant_id);

            if ($variant === null || ! $product->has_variants) {
                return null;
            }

            $variant->setRelation('product', $product);
        }

        $unit = $variant ?? $product;
        $actions = $this->availability->actionsFor($unit);

        if ($actions->outOfStock || ! in_array($actions->mode, [SalesMode::Cart, SalesMode::Reservation, SalesMode::Both], true)) {
            return null;
        }

        $available = $unit->availableQty();

        if ($this->sales->stock_tracking && ! $this->sales->allow_backorder && $available !== null && $available < $this->catalog->stock_subscription_threshold) {
            return null;
        }

        return ['product' => $product, 'variant' => $variant];
    }

    /**
     * Everything the message says, as the recipient's group sees it.
     *
     * @return array{name: string, variant: string|null, url: string, price: string|null, productId: int, variantId: int|null}|null
     */
    private function offer(StockSubscription $subscription, CustomerGroup $group): ?array
    {
        return $this->asGroup($group, function () use ($subscription, $group): ?array {
            $unit = $this->sellableUnit($subscription);

            if ($unit === null) {
                return null;
            }

            ['product' => $product, 'variant' => $variant] = $unit;
            $price = null;

            if (! $product->price_on_request && $this->viewer->access()->showsPrices()) {
                $price = Money::format($this->prices->resolve($variant ?? $product, $group, 1)->unitPrice);
            }

            return [
                'name' => $product->name,
                'variant' => $variant !== null ? ($this->labels->for($variant) ?: $variant->sku) : null,
                'url' => route('product.show', $variant !== null ? ['slug' => $product->slug, 'variant' => $variant->id] : ['slug' => $product->slug]),
                'price' => $price,
                'productId' => $product->id,
                'variantId' => $variant?->id,
            ];
        });
    }

    /**
     * @param  array{name: string, variant: string|null, url: string, price: string|null, productId: int, variantId: int|null}  $offer
     */
    private function mail(StockSubscription $subscription, string $email, array $offer): void
    {
        Mail::to($email)->send(new BackInStockMail($offer['name'], $offer['variant'], $offer['url'], $offer['price'], $subscription->messageKey()));
    }

    /**
     * The letter replacing a Telegram message goes once, whichever of the two paths notices the failure first.
     *
     * @param  array{name: string, variant: string|null, url: string, price: string|null, productId: int, variantId: int|null}  $offer
     */
    private function mailOnce(StockSubscription $subscription, string $email, array $offer): void
    {
        if (Cache::add('stock-subscription-mail:'.$subscription->messageKey(), true, now()->addDays(31))) {
            $this->mail($subscription, $email, $offer);
        }
    }
}
