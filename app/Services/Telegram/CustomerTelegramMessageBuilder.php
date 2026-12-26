<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\WholesaleApplicationStatus;
use App\Models\Export;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\Page;
use App\Models\Review;
use App\Models\Shipment;
use App\Models\WholesaleApplication;
use App\Services\Delivery\Shipments\ShipmentText;
use App\Services\Loyalty\LoyaltyNotices;
use App\Services\Notifications\HtmlEscaper;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\TrackingLink;
use App\Services\Returns\ReturnPresenter;
use App\Services\Reviews\ReviewLinks;
use App\Settings\GeneralSettings;
use App\Settings\TelegramSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use App\Support\OrderTenderLines;

/**
 * Texts and buttons of the customer Telegram messages (TN-03, NF-62, NF-64): `parse_mode=HTML`, every interpolated value
 * goes through {@see HtmlEscaper}, the texts are templates of `lang/ru/telegram_notify.php`. Only data of the recipient
 * is used (the request itself, the shop phone). Every message carries the «Не присылать уведомления» button (TN-06).
 */
class CustomerTelegramMessageBuilder
{
    /** Callback data of the «Не присылать уведомления» button. */
    public const STOP_CALLBACK = 'tn:stop';

    /** Item lines shown in a message; the rest is «…и ещё N поз.». */
    private const MAX_ITEM_LINES = 15;

    /** Longest item name in characters. */
    private const NAME_LIMIT = 100;

    public function __construct(
        private readonly TelegramSettings $settings,
        private readonly TelegramBotSetup $setup,
    ) {}

    public function created(Order $order): string
    {
        $order->loadMissing('items');

        $lines = [
            '<b>'.$this->e(__('telegram_notify.created.title', ['number' => $order->number])).'</b>',
            $this->e(__('telegram_notify.type')).': '.$this->e($order->type->label()),
            '',
            ...$this->itemLines($order),
        ];

        $lines = [...$lines, ...$this->totalLines($order)];

        if (filled($order->delivery_method)) {
            $lines[] = $this->e(__('telegram_notify.delivery')).': '.$this->e($order->delivery_method);
        }

        if (filled($order->delivery_address)) {
            $lines[] = $this->e(__('telegram_notify.address')).': '.$this->e($order->delivery_address);
        }

        if ($order->type === OrderType::Reservation && $order->reserved_until !== null) {
            $lines[] = $this->e(__('telegram_notify.reserved_until')).': '.$this->e($order->reserved_until->format('d.m.Y H:i'));
        }

        return $this->join($lines);
    }

    public function plain(string $text): string
    {
        return $this->e($text);
    }

    public function status(Order $order, OrderStatus $to): string
    {
        $lines = [
            '<b>'.$this->e(__('telegram_notify.status.title', ['type' => $order->type->label(), 'number' => $order->number])).'</b>',
            $this->e(__('telegram_notify.status.status')).': '.$this->e($to->label($order->type)),
        ];

        if ($order->type === OrderType::Reservation && $to === OrderStatus::Reserved && $order->reserved_until !== null) {
            $lines[] = $this->e(__('telegram_notify.reserved_until')).': '.$this->e($order->reserved_until->format('d.m.Y H:i'));
        }

        // LP-09.
        if ($to === OrderStatus::Completed && $order->points_accrued > 0) {
            $lines[] = $this->e(app(LoyaltyNotices::class)->accruedLine($order));
        }

        // TR-06: the status «Отправлен» carries the service and the number.
        if ($to === OrderStatus::Shipped) {
            $lines = [...$lines, ...$this->trackingLines($order)];
        }

        return $this->join($lines);
    }

    /** PS-07: a payment or a refund; never a cash receipt (NF-87). */
    public function payment(Order $order, bool $refund, int $amount, PaymentSummary $summary): string
    {
        $lines = [
            '<b>'.$this->e(__('telegram_notify.payment.'.($refund ? 'refund_title' : 'paid_title'), ['number' => $order->number])).'</b>',
            $this->e(__('telegram_notify.payment.'.($refund ? 'refund_amount' : 'paid_amount'), ['amount' => Money::format($amount)])),
            ...($summary->certificate > 0 && $summary->total === 0 ? [] : [$this->e(__('payments.paid_of', ['paid' => Money::format($summary->paid), 'total' => Money::format($summary->total)]))]),
            ...$this->tenderLines($order),
        ];

        if ($summary->remaining() > 0) {
            $lines[] = $this->e(__('payments.remaining', ['amount' => Money::format($summary->remaining())]));
        }

        return $this->join([...$lines, '', $this->e(__('payments.not_receipt'))]);
    }

    /** RT-19: positions, the amount and «not a cash receipt»; never the reason. */
    public function returned(Order $order, OrderReturn $return): string
    {
        $items = $return->items()->with('orderItem')->get();
        $lines = [
            '<b>'.$this->e(__('telegram_notify.returned.title', [
                'return' => $return->number, 'number' => $order->number, 'date' => (string) $return->posted_at?->format('d.m.Y'),
            ])).'</b>',
        ];

        foreach ($items->take(20) as $item) {
            $lines[] = $this->e(__('telegram_notify.returned.item', ['name' => (string) $item->orderItem?->displayName(), 'qty' => $item->qty]));
        }

        if ($items->count() > 20) {
            $lines[] = $this->e(__('telegram_notify.more_items', ['count' => $items->count() - 20]));
        }

        $lines[] = $this->e(__('telegram_notify.returned.amount', ['amount' => Money::format(Money::fromRubles($return->refund_amount))]));

        foreach (ReturnPresenter::tenderLines($order, $return) as $splitLine) {
            $lines[] = $this->e($splitLine);
        }
        $money = trim(app(WarehouseSettings::class)->returns_money_text);

        return $this->join([...$lines, '', ...($money === '' ? [] : [$this->e($money)]), $this->e(__('payments.not_receipt'))]);
    }

    public function tracking(Order $order): string
    {
        return $this->join([
            '<b>'.$this->e(__('telegram_notify.tracking.title', ['number' => $order->number])).'</b>',
            ...$this->trackingLines($order),
        ]);
    }

    /** TK-10. */
    public function shipment(Order $order, Shipment $shipment, bool $arrived): string
    {
        return $this->join([
            '<b>'.$this->e(__($arrived ? 'shipments.notify.arrived_title' : 'shipments.notify.courier_title', ['number' => $order->number])).'</b>',
            ...array_map($this->e(...), app(ShipmentText::class)->lines($order, $shipment, $arrived)),
        ]);
    }

    /**
     * @return list<string>
     */
    private function trackingLines(Order $order): array
    {
        $tracking = app(TrackingLink::class)->block($order);

        if ($tracking === null) {
            return [];
        }

        return [
            $this->e(__('order_desk.tracking.carrier')).': '.$this->e($tracking['carrier'] ?? '—'),
            $this->e(__('order_desk.tracking.number')).': <code>'.$this->e($tracking['number']).'</code>',
        ];
    }

    /** The reservation ended without a purchase: its term passed (`expired`) or it was cancelled (`cancelled`). */
    public function reservationEnded(Order $order, OrderStatus $to): string
    {
        $key = $to === OrderStatus::Expired ? 'expired' : 'released';

        return $this->join([
            '<b>'.$this->e(__('telegram_notify.'.$key.'.title', ['number' => $order->number])).'</b>',
            $this->e(__('telegram_notify.'.$key.'.text')),
        ]);
    }

    public function expiring(Order $order): string
    {
        $lines = [
            '<b>'.$this->e(__('telegram_notify.expiring.title', ['number' => $order->number])).'</b>',
            $this->e(__('telegram_notify.reserved_until')).': '.$this->e($order->reserved_until?->format('d.m.Y H:i') ?? '—'),
            $this->e(__('telegram_notify.expiring.text')),
        ];

        $phone = $this->shopPhone();

        if ($phone !== null) {
            $lines[] = $this->e(__('telegram_notify.expiring.phone', ['phone' => $phone]));
        }

        return $this->join($lines);
    }

    public function itemsChanged(Order $order, int $oldTotal, int $newTotal): string
    {
        $order->loadMissing('items');

        $lines = [
            '<b>'.$this->e(__('telegram_notify.items_changed.title', ['number' => $order->number])).'</b>',
            '',
            ...$this->itemLines($order),
        ];

        $lines[] = $oldTotal === $newTotal
            ? $this->e(__('telegram_notify.total')).': <b>'.$this->e(Money::format($newTotal)).'</b>'
            : $this->e(__('telegram_notify.items_changed.total', ['old' => Money::format($oldTotal), 'new' => Money::format($newTotal)]));

        return $this->join($lines);
    }

    public function wholesale(WholesaleApplication $application, ?string $groupName): string
    {
        if ($application->status === WholesaleApplicationStatus::Approved) {
            return $this->join([
                '<b>'.$this->e(__('telegram_notify.wholesale.approved_title')).'</b>',
                $groupName !== null ? $this->e(__('telegram_notify.wholesale.approved_text', ['group' => $groupName])) : '',
            ]);
        }

        return $this->join([
            '<b>'.$this->e(__('telegram_notify.wholesale.rejected_title')).'</b>',
            filled($application->reject_reason) ? $this->e(__('telegram_notify.wholesale.reason')).': '.$this->e($application->reject_reason) : '',
        ]);
    }

    public function exportReady(Export $export, string $format): string
    {
        return $this->join([
            '<b>'.$this->e(__('telegram_notify.export.title')).'</b>',
            $this->e(__('telegram_notify.export.text', [
                'format' => $format,
                'until' => ($export->expires_at ?? now()->addDay())->format('d.m.Y H:i'),
            ])),
        ]);
    }

    /**
     * BS-07: one product only, nothing promotional. `$price` is null for a group without prices.
     */
    public function backInStock(string $name, ?string $variant, ?string $price): string
    {
        $lines = [
            '<b>'.$this->e(__('back_in_stock.message.title')).'</b>',
            $this->e(mb_strimwidth($name, 0, self::NAME_LIMIT * 2, '…')),
        ];

        if ($variant !== null) {
            $lines[] = $this->e($variant);
        }

        if ($price !== null) {
            $lines[] = $this->e(__('back_in_stock.message.price', ['price' => $price]));
        }

        return $this->join([...$lines, '', $this->e(__('back_in_stock.message.limited')), $this->e(__('back_in_stock.message.once'))]);
    }

    /**
     * «Открыть товар» (`web_app` while the Mini App is on, else the website page) and «Не присылать уведомления».
     *
     * @return array<string, mixed>
     */
    public function productMarkup(int $productId, ?int $variantId, string $url): array
    {
        $text = __('back_in_stock.message.button');
        $button = $this->settings->miniapp_enabled
            ? ['text' => $text, 'web_app' => ['url' => $this->setup->miniAppUrl().'?to=p_'.$productId.($variantId !== null ? '_'.$variantId : '')]]
            : ['text' => $text, 'url' => $this->setup->baseUrl().(string) parse_url($url, PHP_URL_PATH).($variantId !== null ? '?variant='.$variantId : '')];

        return ['inline_keyboard' => [[$button], [['text' => __('telegram_notify.button.stop'), 'callback_data' => self::STOP_CALLBACK]]]];
    }

    /** RV-25: a review published, or rejected / hidden with the reason. */
    public function reviewStatus(Review $review, bool $published): string
    {
        $key = $published ? 'published' : 'rejected';
        $lines = [
            '<b>'.$this->e(__('reviews.notify.'.$key.'.title')).'</b>',
            $this->e(__('reviews.notify.'.$key.'.body', ['product' => mb_strimwidth($review->product->name, 0, self::NAME_LIMIT, '…')])),
        ];

        if (! $published && filled($review->reject_reason)) {
            $lines[] = $this->e(__('reviews.notify.reason', ['reason' => $review->reject_reason]));
        }

        return $this->join($lines);
    }

    /** RV-25: the reply of the shop. */
    public function reviewReply(Review $review): string
    {
        return $this->join([
            '<b>'.$this->e(__('reviews.notify.reply.title')).'</b>',
            $this->e(__('reviews.notify.reply.body', ['product' => mb_strimwidth($review->product->name, 0, self::NAME_LIMIT, '…')])),
            '',
            $this->e(mb_strimwidth((string) $review->reply, 0, 500, '…')),
        ]);
    }

    /**
     * RV-26: the reminder; no prices, discounts or promo codes.
     *
     * @param  list<array{name: string, url: string, image: string|null}>  $links
     */
    public function reviewRequest(Order $order, array $links): string
    {
        return $this->join([
            '<b>'.$this->e(__('reviews.request.title', ['number' => $order->number])).'</b>',
            $this->e(__('reviews.request.intro')),
            '',
            ...array_map(fn (array $link): string => '• <a href="'.$this->e($link['url']).'">'.$this->e($link['name']).'</a>', $links),
            '',
            '<a href="'.$this->e(ReviewLinks::unsubscribe($order)).'">'.$this->e(__('reviews.request.unsubscribe')).'</a>',
        ]);
    }

    /**
     * The inline keyboard: «Открыть заказ» (and «Позвонить в магазин» for an expiring reservation), then «Не присылать
     * уведомления». Without an order the first button opens the shop.
     *
     * @return array<string, mixed>
     */
    public function markup(?Order $order, bool $withCall = false, bool $withTracking = false): array
    {
        $first = [$order !== null ? $this->openOrderButton($order) : $this->openShopButton()];

        // TR-06: «Отследить» next to «Открыть заказ».
        $url = $withTracking && $order !== null ? app(TrackingLink::class)->for($order) : null;

        if ($url !== null) {
            $first[] = ['text' => __('order_desk.tracking.follow'), 'url' => $url];
        }

        if ($withCall) {
            $first[] = ['text' => __('telegram_notify.button.call'), 'url' => $this->contactsUrl()];
        }

        return ['inline_keyboard' => [$first, [['text' => __('telegram_notify.button.stop'), 'callback_data' => self::STOP_CALLBACK]]]];
    }

    /**
     * `web_app` to `{APP_URL}/tg?to=o_{uuid}` (TN-03); the website page of the request while the Mini App is off.
     *
     * @return array<string, mixed>
     */
    private function openOrderButton(Order $order): array
    {
        $text = __('telegram_notify.button.open_order');

        if ($this->settings->miniapp_enabled) {
            return ['text' => $text, 'web_app' => ['url' => $this->setup->miniAppUrl().'?to=o_'.$order->uuid]];
        }

        return ['text' => $text, 'url' => $this->setup->baseUrl().route('order.thanks', $order->uuid, false)];
    }

    /**
     * @return array<string, mixed>
     */
    private function openShopButton(): array
    {
        $text = __('telegram_notify.button.open_shop');

        return $this->settings->miniapp_enabled
            ? ['text' => $text, 'web_app' => ['url' => $this->setup->miniAppUrl()]]
            : ['text' => $text, 'url' => $this->setup->baseUrl().'/'];
    }

    /**
     * `tel:` is not allowed in Telegram buttons, so the button leads to the contacts page of the shop (home page when
     * there is none).
     */
    private function contactsUrl(): string
    {
        $page = Page::query()->active()->where('slug', 'kontakty')->first();

        return $this->setup->baseUrl().($page !== null ? route('page.show', $page->slug, false) : '/');
    }

    private function shopPhone(): ?string
    {
        $phones = array_values(array_filter((array) (app(GeneralSettings::class)->phones ?? [])));

        return $phones === [] ? null : (string) $phones[0];
    }

    /**
     * @return list<string>
     */
    private function itemLines(Order $order): array
    {
        if ($order->items->isEmpty()) {
            return [];
        }

        $lines = [$this->e(__('telegram_notify.items')).':'];

        foreach ($order->items->take(self::MAX_ITEM_LINES) as $item) {
            /** @var OrderItem $item */
            $sum = $item->total === null ? __('telegram_notify.price_on_request') : Money::format(Money::fromRubles($item->total));
            $lines[] = '• '.$this->e(mb_strimwidth($item->displayName(), 0, self::NAME_LIMIT, '…')).' × '.$this->e($item->qty).' — '.$this->e($sum);
        }

        if ($order->items->count() > self::MAX_ITEM_LINES) {
            $lines[] = $this->e(__('telegram_notify.more_items', ['count' => $order->items->count() - self::MAX_ITEM_LINES]));
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function totalLines(Order $order): array
    {
        if ($order->total === null) {
            return [];
        }

        return [
            $this->e(__('telegram_notify.total')).': <b>'.$this->e(Money::format(Money::fromRubles($order->total))).'</b>',
            ...$this->tenderLines($order),
        ];
    }

    /**
     * GC-16: what a certificate paid and what is left to pay; nothing without one.
     *
     * @return list<string>
     */
    private function tenderLines(Order $order): array
    {
        return array_map(fn (array $line): string => $this->e($line['label']).': '.$this->e($line['value']), OrderTenderLines::for($order));
    }

    /**
     * @param  list<string>  $lines
     */
    private function join(array $lines): string
    {
        // A trailing or doubled blank line is noise; empty strings from optional parts are dropped at the ends.
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    private function e(string|int|float|null $value): string
    {
        return HtmlEscaper::e($value);
    }
}
