<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\CertificateBasis;
use App\Enums\CertificateOperation;
use App\Enums\GiftCertificateStatus;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PhoneVerificationDriver;
use App\Enums\ProductKind;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\GiftCertificate;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyReferral;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Certificates\CertificateCode;
use App\Services\Certificates\CertificateLedger;
use App\Services\Certificates\CertificateService;
use App\Services\Certificates\IssueData;
use App\Services\Certificates\LoyaltyState;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Loyalty\ReferralBinding;
use App\Services\Orders\CheckoutData;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Sales\CheckoutMethods;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use App\Settings\PhoneVerificationSettings;
use App\Support\Money;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Throwable;

/**
 * Demo data of version 3.6 (NF-157): three certificates, two demo buyers with points accounts (available and waiting
 * lots), one invitation in «бонусы ожидают» and an order paid with a certificate and points — all through the ordinary
 * services. The switches are on only in memory and never saved (D-234), nothing is sent. Certificate codes go to the
 * console once and into no file. Idempotent; `shop:demo --fresh` removes only rows of the demo customers and of the
 * certificates marked as demo.
 */
final class DemoLoyaltySeeder
{
    private const CUSTOMER_EMAIL = 'demo-customer-loyalty-%d@example.test';

    private const RECIPIENT_EMAIL = 'demo-certificate-%d@example.com';

    /** Apart from the requests of {@see DemoOrderSeeder}: these are removed here. */
    private const ORDER_EMAIL = 'demo-loyalty-order-%d@example.com';

    private const REASON = 'Демо';

    /** Indexes of demo products cheap enough to leave money on the certificate. */
    private const PRODUCTS = [1, 2];

    /**
     * @return array{warnings: list<string>, codes: list<string>}
     */
    public function run(): array
    {
        $result = ['warnings' => [], 'codes' => []];

        if ($this->hasRealCustomers()) {
            return $result;
        }

        $actor = $this->actor();

        if ($actor === null) {
            $result['warnings'][] = (string) __('demo.loyalty_need_staff');

            return $result;
        }

        $events = app('events');
        Event::swap(new NullDispatcher($events));

        try {
            $this->switchOn();
            $certificates = $this->certificates($actor, $result);
            [$referrer, $friend] = $this->customers();
            $this->points($actor, $referrer, 500);
            $this->points($actor, $friend, 200);
            $this->orderWithBoth($referrer, $actor, $certificates[1] ?? null);
            $this->invitation($referrer, $friend, $actor);
        } catch (Throwable $e) {
            $result['warnings'][] = 'loyalty demo: '.$e->getMessage();
        } finally {
            Event::swap($events);
            $this->switchOff();
        }

        return $result;
    }

    /** Before the demo products (the requests refer to them) and before the marketing data removes demo customers. */
    public function fresh(): void
    {
        $this->removeOrders();

        $customers = Customer::query()->where('email', 'like', str_replace('%d', '%', self::CUSTOMER_EMAIL))->pluck('id');
        $certificates = GiftCertificate::query()->where('reason', self::REASON)
            ->where('recipient_email', 'like', str_replace('%d', '%', self::RECIPIENT_EMAIL))->pluck('id');

        if ($customers->isEmpty() && $certificates->isEmpty()) {
            return;
        }

        LoyaltyReferral::query()->whereIn('referrer_id', $customers)->orWhereIn('friend_id', $customers)->delete();

        // Accounts, lots and journal rows go with the customer (cascade).
        foreach (['loyalty_transactions', 'loyalty_lots', 'loyalty_accounts'] as $table) {
            DB::table($table)->whereIn('customer_id', $customers)->delete();
        }

        foreach ($certificates as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    DB::table('gift_certificate_transactions')->where('gift_certificate_id', $id)->delete();
                    DB::table('gift_certificates')->where('id', $id)->delete();
                });
            } catch (Throwable) {
                // An order that is not a demo one was paid with it: it stays.
            }
        }

        foreach (Customer::query()->whereKey($customers)->get() as $customer) {
            try {
                $customer->delete();
            } catch (Throwable) {
                // Requests of the demo customer stay with them.
            }
        }

        // With nothing left the shop looks as if the features were never used.
        $marks = array_filter([
            'certificates_used_at' => DB::table('gift_certificates')->doesntExist(),
            'points_used_at' => DB::table('loyalty_transactions')->doesntExist(),
            'referral_used_at' => DB::table('loyalty_referrals')->doesntExist(),
        ]);

        if ($marks !== []) {
            app(LoyaltyState::class)->write(array_fill_keys(array_keys($marks), null));
        }
    }

    private function removeOrders(): void
    {
        $events = app('events');
        Event::swap(new NullDispatcher($events));

        try {
            foreach (Order::withTrashed()->where('customer_email', 'like', str_replace('%d', '%', self::ORDER_EMAIL))->get() as $order) {
                if (! $order->trashed()) {
                    app(OrderService::class)->delete($order);
                }

                Order::withTrashed()->find($order->id)?->forceDelete();
                $this->markReportDay($order);
            }
        } finally {
            Event::swap($events);
        }
    }

    /** RP-07: the sales reports learn of a demo request, and of its removal, while they are on. */
    private function markReportDay(Order $order): void
    {
        $days = app(ReportDirtyDays::class);

        if ($days->enabled()) {
            $days->markOrder($order);
        }
    }

    /** In memory only: the services read these, nothing is saved. Call again after a service wrote a `*_used_at` mark. */
    private function switchOn(): void
    {
        $loyalty = app(LoyaltySettings::class);
        $phone = app(PhoneVerificationSettings::class);

        $loyalty->certificates_enabled = true;
        $loyalty->points_enabled = true;
        $loyalty->referral_enabled = true;
        $phone->enabled = true;
        $phone->driver = PhoneVerificationDriver::SmsAero->value;
        $phone->provider_login = 'demo';
        $phone->provider_api_key = 'demo';
    }

    private function switchOff(): void
    {
        app(LoyaltySettings::class)->refresh();
        app(PhoneVerificationSettings::class)->refresh();
        app(ViewerContext::class)->actingAs(null);
        Auth::guard('customer')->forgetUser();
    }

    /**
     * An active one, one to be used partly and an expired one.
     *
     * @param  array{warnings: list<string>, codes: list<string>}  $result
     * @return list<GiftCertificate>
     */
    private function certificates(User $actor, array &$result): array
    {
        $existing = GiftCertificate::query()->where('reason', self::REASON)
            ->where('recipient_email', 'like', str_replace('%d', '%', self::RECIPIENT_EMAIL))->orderBy('id')->get();

        if ($existing->isNotEmpty()) {
            return array_values($existing->all());
        }

        $issued = [];

        foreach ([300000, 500000, 100000] as $index => $amount) {
            $this->switchOn();
            $certificate = app(CertificateService::class)->issue($actor, new IssueData(
                amount: $amount,
                basis: CertificateBasis::Gift,
                reason: self::REASON,
                expiresAt: now()->addDays(365),
                recipientName: 'Демо-получатель',
                recipientEmail: sprintf(self::RECIPIENT_EMAIL, $index + 1),
            ));
            $issued[] = $certificate;
            $codes = app(CertificateCode::class);
            $result['codes'][] = $certificate->number.': '.$codes->format($codes->decrypt($certificate));
        }

        // The third one is past its term, as the hourly command would have left it.
        DB::transaction(function () use ($issued): void {
            app(CertificateLedger::class)->post($issued[2]->id, CertificateOperation::Expire, -Money::fromRubles($issued[2]->balance), [],
                fn (GiftCertificate $row) => $row->forceFill(['status' => GiftCertificateStatus::Expired, 'expires_at' => now()->subDay()->endOfDay()]));
        });

        return $issued;
    }

    /**
     * @return array{0: Customer, 1: Customer}
     */
    private function customers(): array
    {
        $customers = [];

        foreach ([1 => 'Алина', 2 => 'Борис'] as $number => $name) {
            $email = sprintf(self::CUSTOMER_EMAIL, $number);
            $customer = Customer::query()->where('email', $email)->first();

            if ($customer === null) {
                $customer = new Customer;
                $customer->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'phone' => sprintf('+7900001%04d', $number),
                    'password' => Str::random(40),
                    'email_verified_at' => now(),
                    'phone_verified_at' => now(),
                    'consent_at' => now(),
                    'customer_group_id' => CustomerGroup::retail()->id,
                    // No notices or reminders for made-up people.
                    'loyalty_notices' => false,
                ])->save();
            }

            $customers[] = $customer;
        }

        return [$customers[0], $customers[1]];
    }

    private function points(User $actor, Customer $customer, int $points): void
    {
        if (! LoyaltyAccount::query()->where('customer_id', $customer->id)->exists()) {
            $this->switchOn();
            app(LoyaltyAdjustments::class)->adjust($actor, $customer->id, $points, self::REASON);
        }
    }

    private function orderWithBoth(Customer $referrer, User $actor, ?GiftCertificate $certificate): void
    {
        if ($certificate === null || Order::withTrashed()->where('customer_email', sprintf(self::ORDER_EMAIL, 51))->exists()) {
            return;
        }

        $this->order($referrer, $actor, 51, 'г. Демонстрационск, ул. Первая, 5', ['gift_certificate_id' => $certificate->id, 'points_to_spend' => 100]);
    }

    private function invitation(Customer $referrer, Customer $friend, User $actor): void
    {
        $this->switchOn();

        if (! LoyaltyReferral::query()->where('friend_id', $friend->id)->exists()) {
            app(ReferralBinding::class)->bind($friend, $referrer);
        }

        if (! Order::withTrashed()->where('customer_email', sprintf(self::ORDER_EMAIL, 52))->exists()) {
            $this->order($friend, $actor, 52, 'г. Демонстрационск, ул. Вторая, 7', []);
        }
    }

    /**
     * An ordinary checkout of the signed-in customer, completed by a staff member.
     *
     * @param  array<string, mixed>  $cartFields
     */
    private function order(Customer $customer, User $actor, int $number, string $address, array $cartFields): void
    {
        $product = $this->product();
        $methods = app(CheckoutMethods::class);

        if (! request()->hasSession()) {
            request()->setLaravelSession(app('session.store'));
        }

        Auth::guard('customer')->setUser($customer);
        app(ViewerContext::class)->actingAs(null);
        $this->switchOn();
        $cart = Cart::query()->create(['token' => (string) Str::uuid()]);

        try {
            app(CartService::class)->add($cart, $product, 1);
            $cart->forceFill(['customer_id' => $customer->id, ...$cartFields])->save();
            $this->switchOn();
            $orders = app(OrderService::class);
            $order = $orders->createFromCart($cart, new CheckoutData(
                name: 'Демо-покупатель '.$number,
                phone: (string) $customer->phone,
                email: sprintf(self::ORDER_EMAIL, $number),
                deliveryKey: $methods->allDeliveries()[0]->key ?? '',
                address: $address,
                paymentKey: $methods->allPayments()[0]->key ?? '',
                comment: null,
                consent: true,
                ip: '0.0.0.0',
                channel: OrderChannel::Web,
            ));

            foreach ([OrderStatus::Confirmed, OrderStatus::Shipped, OrderStatus::Completed] as $status) {
                $this->switchOn();
                $orders->changeStatus($order, $status, $actor, quiet: true);
            }

            // RV-28: the made-up buyers are never reminded.
            Order::query()->whereKey($order->id)->toBase()->update(['review_request_sent_at' => now()]);
            $this->markReportDay($order);
        } finally {
            $cart->delete();
        }
    }

    private function product(): Product
    {
        $skus = array_map(fn (int $index): string => DemoCatalogSeeder::sku($index), self::PRODUCTS);

        return Product::query()->whereIn('sku', $skus)->where('kind', ProductKind::Simple->value)->where('has_variants', false)
            ->where(fn ($query) => $query->whereNull('stock_qty')->orWhere('stock_qty', '>', 3))->orderBy('id')->firstOrFail();
    }

    private function actor(): ?User
    {
        $permissions = app(PermissionService::class);

        return User::query()->where('is_active', true)->orderBy('id')->get()
            ->first(fn (User $user): bool => $permissions->allows($user, 'gift_certificates.create') && $permissions->allows($user, 'loyalty.adjust'));
    }

    private function hasRealCustomers(): bool
    {
        return Customer::query()->whereNull('anonymized_at')
            ->where('email', 'not like', '%@example.test')->where('email', 'not like', '%@example.com')->exists();
    }
}
