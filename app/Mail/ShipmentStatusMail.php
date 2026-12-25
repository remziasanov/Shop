<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\MailTemplateKey;
use App\Enums\ShipmentState;
use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Mail\Concerns\UsesMailTemplate;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Delivery\Shipments\ShipmentText;
use App\Services\Orders\TrackingLink;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** «Заказ ждёт в пункте выдачи» and «Заказ передан курьеру» (TK-10). */
class ShipmentStatusMail extends Mailable
{
    use StripsMarkdownEscapes;
    use UsesMailTemplate;

    public function __construct(
        public readonly Order $order,
        public readonly bool $arrived,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templatedSubject(__($this->arrived ? 'shipments.notify.arrived_title' : 'shipments.notify.courier_title', ['number' => $this->order->number])));
    }

    public function content(): Content
    {
        $shipment = $this->shipment();

        return new Content(markdown: 'mail.shipment-status', with: [
            'order' => $this->order,
            'lines' => $shipment === null ? [] : app(ShipmentText::class)->lines($this->order, $shipment, $this->arrived),
            'tracking' => app(TrackingLink::class)->block($this->order),
        ] + $this->templateBlocks());
    }

    protected function templateKey(): ?MailTemplateKey
    {
        return $this->arrived ? MailTemplateKey::ShipmentArrived : MailTemplateKey::ShipmentCourier;
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        $block = app(TrackingLink::class)->block($this->order);

        return [
            'order_number' => $this->order->number,
            'customer_name' => $this->order->customer_name,
            'carrier' => (string) ($block['carrier'] ?? ''),
            'tracking_number' => (string) ($block['number'] ?? $this->order->tracking_number),
        ];
    }

    private function shipment(): ?Shipment
    {
        // The preview of the editor uses an order that is not stored.
        return $this->order->exists ? Shipment::query()->where('order_id', $this->order->id)->where('state', ShipmentState::Registered->value)->latest('id')->first() : null;
    }
}
