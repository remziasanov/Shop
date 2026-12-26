<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Enums\OrderStatus;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Order;
use App\Services\Loyalty\LoyaltyNotices;
use App\Services\Orders\TrackingLink;
use App\Services\Reviews\ReviewLinks;
use App\Services\Reviews\ReviewOrderPage;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Support\Money;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Status change notice to the customer; only for the statuses listed in {@see self::NOTIFIABLE} (TZ section 9).
 */
class OrderStatusChangedCustomerMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    /** @var list<OrderStatus> */
    public const NOTIFIABLE = [OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Cancelled, OrderStatus::Reserved];

    public function __construct(public readonly Order $order, public readonly OrderStatus $status)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public static function shouldNotify(OrderStatus $status, ?Order $order = null): bool
    {
        // RV-04: while reviews are on, a guest buyer is mailed about the completed order to get the review link.
        // LP-09: the buyer whose completed order earned points is told in this letter.
        if ($status === OrderStatus::Completed) {
            return $order !== null && (self::reviewLink($order) !== null || $order->points_accrued > 0);
        }

        // TR-06: «Отправлен» is reported only while tracking is on and the shop wants to tell about shipping.
        if ($status === OrderStatus::Shipped) {
            $desk = app(OrderDeskSettings::class);

            return $desk->tracking_enabled && $desk->tracking_notify_shipped;
        }

        return in_array($status, self::NOTIFIABLE, true);
    }

    /**
     * RV-04: the signed review page of a guest's completed order; null while reviews are off, for an account and when
     * nothing is left to rate.
     */
    public static function reviewLink(Order $order): ?string
    {
        if (! app(ReviewSettings::class)->enabled || $order->customer_id !== null || blank($order->customer_email)) {
            return null;
        }

        $page = app(ReviewOrderPage::class);

        return $page->rateable($order) && $page->openProducts($order)->isNotEmpty() ? ReviewLinks::order($order) : null;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__('notifications.mail.status_subject', [
            'type' => $this->order->type->label(),
            'number' => $this->order->number,
            'status' => $this->statusLabel(),
        ])));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.order-status-changed', with: [
            'order' => $this->order->loadMissing('items'),
            'statusLabel' => $this->statusLabel(),
            'reviewUrl' => $this->status === OrderStatus::Completed ? self::reviewLink($this->order) : null,
            'accrued' => $this->status === OrderStatus::Completed && $this->order->points_accrued > 0 ? app(LoyaltyNotices::class)->accruedLine($this->order) : null,
            'tracking' => $this->status === OrderStatus::Shipped ? app(TrackingLink::class)->block($this->order) : null,
        ] + $this->templateBlocks());
    }

    private function statusLabel(): string
    {
        return $this->status->label($this->order->type);
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return MailTemplateKey::forStatus($this->status);
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
            'total' => $this->order->total === null ? '' : Money::format(Money::fromRubles($this->order->total)),
            'status' => $this->statusLabel(),
            'reserved_until' => (string) $this->order->reserved_until?->format('d.m.Y H:i'),
        ];
    }
}
