<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Enums\MailTemplateKey;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Mail\BackInStockMail;
use App\Mail\CertificateExpiringMail;
use App\Mail\CustomerExportReadyMail;
use App\Mail\GiftCertificateMail;
use App\Mail\OrderItemsChangedCustomerMail;
use App\Mail\OrderPaymentCustomerMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderReturnCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Mail\OrderTrackingCustomerMail;
use App\Mail\PointsExpiringMail;
use App\Mail\ReviewRequestMail;
use App\Mail\ShipmentStatusMail;
use App\Mail\WholesaleDecisionMail;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Services\Marketing\MarketingSample;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;

/**
 * ET-07: a letter with an invented buyer and order for the preview and «Отправить себе»; no real request is read.
 */
final class MailTemplateDemo
{
    public function __construct(private readonly MarketingSample $marketing) {}

    /**
     * @param  array{subject?: string|null, intro?: string|null, outro?: string|null, telegram_body?: string|null}  $draft  unsaved texts
     */
    public function mailable(MailTemplateKey $key, array $draft): Mailable
    {
        if ($key->isAdvertising()) {
            return $this->marketing->mail($key, $draft);
        }

        $url = rtrim((string) config('app.url'), '/').'/';

        $mail = match (true) {
            $key->isStatus() => new OrderStatusChangedCustomerMail(
                $this->order(OrderType::Order, OrderStatus::from(substr($key->value, 7))),
                OrderStatus::from(substr($key->value, 7)),
            ),
            default => match ($key) {
                MailTemplateKey::OrderPlaced => new OrderPlacedCustomerMail($this->order(OrderType::Order, OrderStatus::New)),
                MailTemplateKey::ReservationPlaced => new OrderPlacedCustomerMail($this->order(OrderType::Reservation, OrderStatus::New)),
                MailTemplateKey::InquiryPlaced => new OrderPlacedCustomerMail($this->order(OrderType::Inquiry, OrderStatus::New)),
                MailTemplateKey::ItemsChanged => new OrderItemsChangedCustomerMail($this->order(OrderType::Order, OrderStatus::Confirmed), 89000, 99000),
                MailTemplateKey::PaymentReceived, MailTemplateKey::PaymentRefunded => new OrderPaymentCustomerMail(
                    $this->order(OrderType::Order, OrderStatus::Confirmed), $key === MailTemplateKey::PaymentRefunded, 99000, 99000, 99000,
                ),
                MailTemplateKey::Tracking => new OrderTrackingCustomerMail($this->order(OrderType::Order, OrderStatus::Shipped)),
                MailTemplateKey::ShipmentArrived, MailTemplateKey::ShipmentCourier => new ShipmentStatusMail($this->order(OrderType::Order, OrderStatus::Shipped), $key === MailTemplateKey::ShipmentArrived),
                MailTemplateKey::OrderReturn => $this->returnMail(),
                MailTemplateKey::GiftCertificate => new GiftCertificateMail($this->certificate(), 'ABCD-EFGH-JKMN-PQRS'),
                MailTemplateKey::CertificateExpiring => new CertificateExpiringMail($this->certificate()),
                MailTemplateKey::PointsExpiring => new PointsExpiringMail(180, 120, now()->addDays(14)->format('d.m.Y')),
                MailTemplateKey::BackInStock => new BackInStockMail(__('mail_templates.demo.product'), null, $url, '990 ₽'),
                MailTemplateKey::ReviewRequest => new ReviewRequestMail(
                    $this->order(OrderType::Order, OrderStatus::Completed),
                    [['name' => __('mail_templates.demo.product'), 'url' => $url, 'image' => null]],
                ),
                MailTemplateKey::WholesaleApproved, MailTemplateKey::WholesaleRejected => new WholesaleDecisionMail(
                    __('mail_templates.demo.name'), $key === MailTemplateKey::WholesaleApproved, __('mail_templates.demo.group'), [], __('mail_templates.demo.reason'), $url,
                ),
                default => new CustomerExportReadyMail(__('mail_templates.demo.name'), 'XLSX', $url, now()->addDays(7)->format('d.m.Y')),
            },
        };

        return $mail->withTemplateDraft($draft);
    }

    private function certificate(): GiftCertificate
    {
        $certificate = new GiftCertificate;
        // Raw attributes of a model that is never saved: certificate balances are written by the ledger only (NF-153).
        $certificate->setRawAttributes([
            'number' => 'D-000001', 'code_tail' => 'PQRS', 'initial_amount' => '3000.00', 'balance' => '3000.00',
            'expires_at' => now()->addMonths(6)->format('Y-m-d H:i:s'), 'recipient_name' => __('mail_templates.demo.name'), 'message' => null,
        ]);

        return $certificate;
    }

    private function order(OrderType $type, OrderStatus $status): Order
    {
        $order = new Order;
        $order->forceFill([
            'id' => 0,
            'uuid' => '00000000-0000-4000-8000-000000000000',
            'number' => 'D-000001',
            'type' => $type,
            'status' => $status,
            'customer_name' => __('mail_templates.demo.name'),
            'customer_email' => 'buyer@example.test',
            // Both mean «nothing to look up»: no review link and no Telegram link for this request.
            'customer_id' => 0,
            'telegram_account_id' => 0,
            'delivery_method' => __('mail_templates.demo.delivery'),
            'delivery_price' => '0.00',
            'items_total' => '990.00',
            'total' => '990.00',
            'auto_discount' => '0.00',
            'promo_discount' => '0.00',
            'manual_discount' => '0.00',
            'reserved_until' => now()->addDays(3),
            'tracking_number' => 'DEMO123456',
            'shipping_carrier_name' => __('mail_templates.demo.carrier'),
        ]);

        return $order->setRelation('items', new Collection([$this->item()]));
    }

    private function item(): OrderItem
    {
        $item = new OrderItem;
        $item->forceFill(['id' => 0, 'name' => __('mail_templates.demo.product'), 'qty' => 1, 'price' => '990.00', 'total' => '990.00']);

        return $item;
    }

    private function returnMail(): OrderReturnCustomerMail
    {
        $return = new OrderReturn;
        $return->forceFill(['number' => 'R-000001', 'posted_at' => now(), 'refund_amount' => '990.00']);
        $line = new OrderReturnItem;
        $line->forceFill(['qty' => 1]);
        $line->setRelation('orderItem', $this->item());
        $return->setRelation('items', new Collection([$line]));

        return new OrderReturnCustomerMail($this->order(OrderType::Order, OrderStatus::Completed), $return, __('mail_templates.demo.money'));
    }
}
