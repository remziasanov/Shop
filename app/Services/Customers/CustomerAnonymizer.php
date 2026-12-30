<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Enums\AuditAction;
use App\Events\CustomerAnonymizing;
use App\Models\Cart;
use App\Models\CookieConsent;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerNotification;
use App\Models\CustomerVerificationCode;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\StockSubscription;
use App\Models\TelegramAccount;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\Certificates\CertificatePersonalData;
use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\Delivery\OrderDeliveryRecorder;
use App\Services\Delivery\Shipments\ShipmentService;
use App\Services\Export\CustomerExportService;
use App\Services\Loyalty\LoyaltyPersonalData;
use App\Services\Marketing\MarketingAccountErasure;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Services\Reviews\ReviewAccountErasure;
use App\Services\Users\AuditLogger;
use App\Settings\LegalSettings;
use App\Settings\SalesSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Anonymization of a customer (CA-17, 152-FZ). Everything runs in one transaction and repeating it changes nothing.
 *
 *  - The customer: name «Удалённый покупатель», e-mail `deleted-{id}@anonymous.invalid`, no phone, a random password,
 *    blocked, `anonymized_at` set, every session ended. The row stays, so requests keep pointing at it.
 *  - Deleted: favorites and «back in stock» requests (by the customer and by the old address, NF-69), the Telegram account (kept without customer data when a staff user is linked, TG-06), addresses, company, cabinet notifications, history exports (CX-06), e-mail codes, phone verification records (PV-08), carts, reviews by the setting and review reminder refusals (RV-29). Features with personal data of their
 *    own (wholesale applications) erase it in a listener of {@see CustomerAnonymizing}, which fires first, inside
 *    the transaction.
 *  - Requests of the customer (guest requests with the verified address are linked first) lose name, phone, e-mail, delivery address, comment, user agent and consent IP; items,
 *    amounts and statuses stay for the accounting.
 *  - The journal entry (RB-12) carries ids and the source only, no personal data.
 */
final class CustomerAnonymizer
{
    public const DELETED_NAME = 'Удалённый покупатель';

    public const EMAIL_DOMAIN = 'anonymous.invalid';

    /** Fields of `order_changes` whose values are the customer's personal data (written by OrderEditor). */
    public const JOURNAL_PERSONAL_FIELDS = ['customer_name', 'customer_phone', 'customer_email', 'customer_comment', 'delivery_address', 'tracking_number', 'tracking_url', 'tracking_mailed', 'payment_void_reason', 'return_cancel_reason', 'return_reason_comment', 'destination', 'pickup_point'];

    /** Filler for the NOT NULL consent IP of a request. */
    public const NO_IP = '0.0.0.0';

    /**
     * Attempts after a deadlock: the customer is locked before the points account here, while a journal row of points
     * takes the customer's foreign-key lock after the account. Files are removed after commit only, so a retry is safe.
     */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OrderLinker $linker,
        private readonly OrderDeliveryRecorder $deliveries,
        private readonly ShipmentService $shipments,
        private readonly CompanyAccountErasure $companies,
    ) {}

    /**
     * @param  string  $source  `admin`, `system` (the grace period passed) or `self`; goes to the journal
     * @return bool false when the customer was anonymized before (nothing is done)
     */
    public function anonymize(Customer $customer, ?User $actor = null, string $source = 'system'): bool
    {
        // NF-180: the locks of a checkout are taken in its order (carts, companies, then the customer row). The ids are
        // read before the transaction, so that its snapshot is not older than the locks.
        $id = (int) $customer->getKey();
        $companyIds = $this->companies->companyIds($id);
        // Also the carts collected for these companies: deleting a company empties the reference in them.
        $cartIds = Cart::query()->where('customer_id', $id)->orWhereIn('customer_company_id', $companyIds)->pluck('id')->all();

        return DB::transaction(function () use ($customer, $actor, $source, $cartIds, $companyIds): bool {
            if ($cartIds !== []) {
                Cart::query()->whereKey($cartIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }

            $this->companies->lockCompanies($companyIds);

            /** @var Customer|null $locked */
            $locked = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->anonymized_at !== null) {
                return false;
            }

            $oldEmail = $locked->email;
            // NF-133: the remembered pickup point (PP-11) says where the customer lives.
            $locked->forceFill(['last_pickup_point_id' => null])->saveQuietly();

            // Guest requests placed with the verified address that were not linked yet (the customer has not signed in
            // since) are the customer's data too: link them first so the wipe below reaches them.
            $this->linker->link($locked);

            // Before anything is wiped: listeners read the customer's data they have to erase.
            CustomerAnonymizing::dispatch($locked);

            // CO-10: companies are handed over, closed or removed first; the payer of the orders of a company that stays is
            // kept for its documents.
            $surviving = $this->companies->erase($locked->id, $oldEmail);
            // NF-178: an open debt does not stop the erasure; the orders keep their snapshot, the terms stop.
            CreditAccounts::deactivate('customer_id', $locked->id);
            Order::withTrashed()->where('customer_id', $locked->id)
                ->where(fn ($query) => $query->whereNull('customer_company_id')->orWhereNotIn('customer_company_id', $surviving))
                ->update(['payer_snapshot' => null]);

            Order::withTrashed()->where('customer_id', $locked->id)->update([
                'customer_name' => self::DELETED_NAME,
                'customer_phone' => '',
                'customer_email' => null,
                'delivery_address' => null,
                // NF-85: the number and the typed-in address lead to the parcel of this person.
                'tracking_number' => null,
                'tracking_url' => null,
                'customer_comment' => null,
                'user_agent' => null,
                'consent_ip' => self::NO_IP,
                // NF-78: the technical fields of the source go; the labels are not personal data and stay.
                'referrer_host' => null,
                'landing_path' => null,
                // OE-08: an edit form opened before the wipe must not write the old contacts back.
                'version' => DB::raw('version + 1'),
            ]);

            // CA-17: the change journal copies old and new values of the contact fields; the rows stay (who, what, when).
            // The ids are read first and updated in chunks: on MySQL 5.7 a subquery in a single-table UPDATE is a
            // dependent subquery (a scan of the whole journal per customer inside the transaction).
            $orderIds = Order::withTrashed()->where('customer_id', $locked->id)->pluck('id')->all();

            foreach (array_chunk($orderIds, 500) as $chunk) {
                OrderChange::query()
                    ->whereIn('field', self::JOURNAL_PERSONAL_FIELDS)
                    ->whereIn('order_id', $chunk)
                    ->update(['old_value' => null, 'new_value' => null]);

                // NF-133.
                $this->deliveries->anonymize(array_map(intval(...), $chunk));
                $this->shipments->anonymize(array_map(intval(...), $chunk));

                // RT-24: the free text of returns goes; amounts, quantities and reason codes stay.
                OrderReturn::query()->whereIn('order_id', $chunk)
                    ->where(fn ($query) => $query->whereNotNull('reason_comment')->orWhereNotNull('cancel_reason'))
                    ->update(['reason_comment' => null, 'cancel_reason' => null]);

                // NF-85: the comment of a payment is free text of the staff and may name the person; so is a method typed
                // in under «Другое». Amounts and statuses stay for the accounting.
                OrderPayment::query()->whereIn('order_id', $chunk)->whereNotNull('comment')->update(['comment' => null]);
                OrderPayment::query()
                    ->whereIn('order_id', $chunk)
                    ->whereNotNull('method')
                    ->whereNotIn('method', $this->configuredPaymentMethods())
                    ->update(['method' => __('payments.other_method')]);
            }

            CustomerAddress::query()->where('customer_id', $locked->id)->delete();
            CustomerNotification::query()->where('customer_id', $locked->id)->delete();
            // RV-29: reviews (deleted or left without a name, by the setting) and refusals of review reminders.
            app(ReviewAccountErasure::class)->erase($locked, $oldEmail, $locked->phone);
            // NF-69: favorites and «back in stock» requests, also the ones left as a guest with the same address.
            WishlistItem::query()->where('customer_id', $locked->id)->delete();
            StockSubscription::query()->where('customer_id', $locked->id)->delete();
            StockSubscription::query()->where('recipient_key', StockSubscription::emailKey($oldEmail))->delete();
            // Also the ones left in the Mini App before the sign-in: before the Telegram link is erased below.
            StockSubscription::query()
                ->whereIn('telegram_account_id', TelegramAccount::query()->where('customer_id', $locked->id)->select('id'))
                ->delete();
            // CX-06: the history exports (files and rows) hold the same personal data.
            app(CustomerExportService::class)->purgeForCustomer($locked);
            CustomerVerificationCode::query()->where('customer_id', $locked->id)->orWhere('email', $oldEmail)->delete();
            // PV-08: the verification records of the customer and of the customer's own number.
            app(PhoneVerificationService::class)->deleteForCustomer($locked);
            $this->eraseTelegram($locked);
            // CK-15: the choice and its time stay in the journal, without the person.
            if (app(LegalSettings::class)->cookie_journal_seen) {
                CookieConsent::query()->where('customer_id', $locked->id)->update(['customer_id' => null, 'ip' => null, 'user_agent' => null]);
            }
            // NF-122: queued advertising, segment figures, personal codes.
            app(MarketingAccountErasure::class)->erase($locked);

            foreach (Cart::query()->where('customer_id', $locked->id)->pluck('id') as $cartId) {
                Cart::query()->whereKey($cartId)->delete();
            }

            // NF-154 (stage 34), after the carts (NF-152: certificates are locked last); nothing while none was issued.
            app(CertificatePersonalData::class)->anonymize($locked, $oldEmail);
            // NF-154: the points account is emptied last (NF-152); nothing while points were never used.
            app(LoyaltyPersonalData::class)->anonymize($locked);

            $locked->forceFill([
                'name' => self::DELETED_NAME,
                'email' => 'deleted-'.$locked->id.'@'.self::EMAIL_DOMAIN,
                'phone' => null,
                'phone_verified_at' => null,
                'review_requests' => null,
                'marketing_email_at' => null,
                'marketing_telegram_at' => null,
                'marketing_email_failed_at' => null,
                'marketing_email_failures' => 0,
                'loyalty_notices' => true,
                'referral_code' => null,
                'password' => Str::random(64),
                'remember_token' => Str::random(60),
                'is_blocked' => true,
                'blocked_reason' => null,
                'consent_ip' => null,
                'deletion_requested_at' => null,
                // NF-178: the contract of a person ends with the account.
                'price_list_id' => null,
                'anonymized_at' => now(),
            ])->save();
            $locked->increment('auth_version');

            $this->audit->record(AuditAction::CustomerAnonymized, $actor, $locked, ['source' => $source]);

            return true;
        }, self::ATTEMPTS);
    }

    /**
     * @return list<string> the names of the payment methods of the settings, switched-off ones included
     */
    private function configuredPaymentMethods(): array
    {
        return array_values(array_map(
            fn (array $row): string => (string) ($row['name'] ?? ''),
            app(SalesSettings::class)->payment_methods,
        ));
    }

    /**
     * TG-06: the Telegram name, username and phone are personal data. The row goes with the customer; when a staff user
     * is linked to the same Telegram the row stays for the staff and only the customer side is cleared.
     */
    private function eraseTelegram(Customer $customer): void
    {
        TelegramLinkToken::query()->where('customer_id', $customer->id)->delete();

        /** @var TelegramAccount|null $account */
        $account = TelegramAccount::query()->where('customer_id', $customer->id)->first();

        if ($account === null) {
            return;
        }

        if ($account->user_id === null) {
            // Orders and carts pointing at the row are released by the foreign keys (SET NULL / CASCADE).
            $account->delete();

            return;
        }

        Order::withTrashed()->where('customer_id', $customer->id)->update(['telegram_account_id' => null]);
        $account->forceFill([
            'customer_id' => null,
            'customer_auth_version' => null,
            'phone' => null,
            'phone_verified_at' => null,
        ])->save();
    }
}
