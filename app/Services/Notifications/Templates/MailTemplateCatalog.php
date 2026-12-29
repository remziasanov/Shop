<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Enums\MailTemplateKey;
use App\Mail\ApiTokenExpiringMail;
use App\Mail\AutomationNoticeMail;
use App\Mail\BackInStockMail;
use App\Mail\CertificateExpiringMail;
use App\Mail\CompanyInvitationMail;
use App\Mail\CompanyOrderMail;
use App\Mail\CreditDigestMail;
use App\Mail\CreditReminderMail;
use App\Mail\CustomerAccountExistsMail;
use App\Mail\CustomerCodeGuessingMail;
use App\Mail\CustomerCodeMail;
use App\Mail\CustomerEmailChangedMail;
use App\Mail\CustomerExportReadyMail;
use App\Mail\ExchangeAlertMail;
use App\Mail\GiftCertificateMail;
use App\Mail\LowStockDigestMail;
use App\Mail\MarketingMail;
use App\Mail\MarketingTestMail;
use App\Mail\NewRequestShopMail;
use App\Mail\NewReviewShopMail;
use App\Mail\OrderItemsChangedCustomerMail;
use App\Mail\OrderPaymentCustomerMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderReturnCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Mail\OrderTrackingCustomerMail;
use App\Mail\PhoneVerificationAlertMail;
use App\Mail\PointsExpiringMail;
use App\Mail\PriceListExpiringMail;
use App\Mail\ReviewAuthorMail;
use App\Mail\ReviewRequestMail;
use App\Mail\ShipmentStatusMail;
use App\Mail\StaffSecurityNoticeMail;
use App\Mail\TelegramLinkedMail;
use App\Mail\TestMail;
use App\Mail\WebhookDisabledMail;
use App\Mail\WholesaleApplicationShopMail;
use App\Mail\WholesaleDecisionMail;

/**
 * ET-02, ET-05: the one list of editable mails and their variables. A test checks that every mail class of the project
 * is either here or among the exceptions.
 */
final class MailTemplateCatalog
{
    /** Mails the editor never changes: codes and security (D-301), mails to the shop, tests, the review reply. */
    public const EXCLUDED = [
        CustomerCodeMail::class,
        CustomerAccountExistsMail::class,
        CustomerCodeGuessingMail::class,
        CustomerEmailChangedMail::class,
        TelegramLinkedMail::class,
        NewRequestShopMail::class,
        NewReviewShopMail::class,
        WholesaleApplicationShopMail::class,
        LowStockDigestMail::class,
        PhoneVerificationAlertMail::class,
        ReviewAuthorMail::class,
        TestMail::class,
        MarketingTestMail::class,
        // Stage 36 (WH-08): the notice about a switched off webhook address has a fixed text.
        WebhookDisabledMail::class,
        ExchangeAlertMail::class,
        ApiTokenExpiringMail::class,
        // CP-07: a service notice with a fixed text.
        PriceListExpiringMail::class,
        // CR-06: service messages about a debt with a fixed text.
        CreditReminderMail::class,
        CreditDigestMail::class,
        // CO-07, CO-11: service letters with a fixed text.
        CompanyInvitationMail::class,
        CompanyOrderMail::class,
        // AR-04: the text of a rule notice is built by the rule.
        AutomationNoticeMail::class,
        // Stage 35: service messages about the staff account have fixed texts.
        StaffSecurityNoticeMail::class,
    ];

    /**
     * @return class-string the mail class that sends the key
     */
    public function mailClass(MailTemplateKey $key): string
    {
        return match (true) {
            $key->isAdvertising() => MarketingMail::class,
            $key->isStatus() => OrderStatusChangedCustomerMail::class,
            default => match ($key) {
                MailTemplateKey::OrderPlaced, MailTemplateKey::ReservationPlaced, MailTemplateKey::InquiryPlaced => OrderPlacedCustomerMail::class,
                MailTemplateKey::ItemsChanged => OrderItemsChangedCustomerMail::class,
                MailTemplateKey::PaymentReceived, MailTemplateKey::PaymentRefunded => OrderPaymentCustomerMail::class,
                MailTemplateKey::Tracking => OrderTrackingCustomerMail::class,
                MailTemplateKey::ShipmentArrived, MailTemplateKey::ShipmentCourier => ShipmentStatusMail::class,
                MailTemplateKey::OrderReturn => OrderReturnCustomerMail::class,
                MailTemplateKey::GiftCertificate => GiftCertificateMail::class,
                MailTemplateKey::CertificateExpiring => CertificateExpiringMail::class,
                MailTemplateKey::PointsExpiring => PointsExpiringMail::class,
                MailTemplateKey::BackInStock => BackInStockMail::class,
                MailTemplateKey::ReviewRequest => ReviewRequestMail::class,
                MailTemplateKey::WholesaleApproved, MailTemplateKey::WholesaleRejected => WholesaleDecisionMail::class,
                MailTemplateKey::ExportReady => CustomerExportReadyMail::class,
                default => MarketingMail::class,
            },
        };
    }

    /**
     * @return list<string> names usable as `{name}` in the texts of the key
     */
    public function variables(MailTemplateKey $key): array
    {
        $order = ['order_number', 'customer_name'];
        $promo = ['promo_code', 'promo_discount', 'promo_until'];

        $names = match (true) {
            $key->isStatus() => [...$order, 'total', 'status', 'reserved_until'],
            default => match ($key) {
                MailTemplateKey::OrderPlaced, MailTemplateKey::InquiryPlaced => [...$order, 'total', 'pickup_or_delivery'],
                MailTemplateKey::ReservationPlaced => [...$order, 'total', 'pickup_or_delivery', 'reserved_until'],
                MailTemplateKey::ItemsChanged => [...$order, 'total'],
                MailTemplateKey::PaymentReceived, MailTemplateKey::PaymentRefunded => [...$order, 'amount', 'total'],
                MailTemplateKey::Tracking, MailTemplateKey::ShipmentArrived, MailTemplateKey::ShipmentCourier => [...$order, 'carrier', 'tracking_number'],
                MailTemplateKey::OrderReturn => [...$order, 'return_number', 'amount'],
                MailTemplateKey::GiftCertificate => ['recipient_name', 'amount', 'code', 'expires', 'check_url'],
                MailTemplateKey::CertificateExpiring => ['code_tail', 'balance', 'expires', 'check_url'],
                MailTemplateKey::PointsExpiring => ['balance', 'expiring', 'date', 'account_url'],
                MailTemplateKey::BackInStock => ['product_name', 'variant', 'price'],
                MailTemplateKey::ReviewRequest => $order,
                MailTemplateKey::WholesaleApproved => ['customer_name', 'group_name'],
                MailTemplateKey::WholesaleRejected => ['customer_name', 'reason'],
                MailTemplateKey::ExportReady => ['customer_name', 'format', 'until'],
                MailTemplateKey::AbandonedCart, MailTemplateKey::ChainWelcome => ['customer_name', ...$promo],
                MailTemplateKey::ChainWinback => ['customer_name', 'days_since_order', ...$promo],
                MailTemplateKey::ChainRepeat => ['customer_name', 'order_number', 'days_since_order', ...$promo],
                default => [],
            },
        };

        return [...$names, 'shop_name', ...($key->isAdvertising() ? [] : ['shop_phone'])];
    }
}
