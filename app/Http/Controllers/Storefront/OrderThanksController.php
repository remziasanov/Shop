<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\OrderType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Account\RegisterController;
use App\Models\Order;
use App\Models\TelegramAccount;
use App\Services\Access\ViewerContext;
use App\Services\Analytics\EcommercePayload;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Analytics\PurchaseFlag;
use App\Services\Delivery\Shipments\ShipmentHistory;
use App\Services\Loyalty\LoyaltyHints;
use App\Services\Seo\SeoBuilder;
use App\Services\Seo\SeoMeta;
use App\Services\Telegram\TelegramLinkService;
use App\Settings\CustomerSettings;
use App\Settings\SalesSettings;
use App\Support\TelegramMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class OrderThanksController extends Controller
{
    /** The request the last opened «Спасибо» page showed, for `/order/thanks` (AN-10). */
    public const SHOWN_KEY = 'analytics.thanks_order';

    /**
     * SF-47, SF-52: the order is addressed by its unguessable UUID only; the page is not indexed. AN-10: the page replaces
     * its address with `/order/thanks` before any counter.
     */
    public function __invoke(Request $request, string $uuid): Response
    {
        abort_unless(Str::isUuid($uuid), 404);

        $order = Order::query()->where('uuid', $uuid)->with('items')->firstOrFail();
        // The same answer as for an unknown identifier.
        abort_unless($this->linkOpens($order), 404);
        $request->session()->put(self::SHOWN_KEY, $order->uuid);

        return $this->page($order, sendEvents: true);
    }

    /**
     * AN-10: the reload of a «Спасибо» page: the request remembered in the session, or a page without any request data.
     * No Metrika events here (AN-07).
     */
    public function remembered(Request $request): Response
    {
        $uuid = $request->session()->get(self::SHOWN_KEY);
        $order = is_string($uuid) ? Order::query()->where('uuid', $uuid)->with('items')->first() : null;

        return $order === null || ! $this->linkOpens($order)
            ? $this->noStore(response()->view('storefront.order-thanks-generic', ['seo' => $this->seo()]))
            : $this->page($order, sendEvents: false);
    }

    private function page(Order $order, bool $sendEvents): Response
    {
        $settings = app(SalesSettings::class);
        $viewer = app(ViewerContext::class);
        $text = match ($order->type->value) {
            'reservation' => $settings->thanks_reservation_text,
            'inquiry' => $settings->thanks_inquiry_text,
            default => $settings->thanks_order_text,
        };

        // CA-27: a guest who left an e-mail can create an account with it (registration must be on).
        $offerAccount = app(CustomerSettings::class)->registration_enabled
            && $viewer->customer() === null
            && $order->customer_id === null
            && filled($order->customer_email);

        if ($offerAccount) {
            // The registration form is prefilled from this order, for this session only: the address never travels in a URL
            // (it would end up in server logs and Referer headers, NF-15).
            request()->session()->put(RegisterController::THANKS_ORDER_KEY, $order->uuid);
        }

        // MR-11: the other request of the same checkout (the order and the reservation point at each other), order first.
        $related = $order->related_order_id !== null ? Order::query()->whereKey($order->related_order_id)->with('items')->first() : null;
        $related = $related !== null && $this->linkOpens($related) ? $related : null;
        $orders = $related === null ? [$order] : collect([$order, $related])->sortBy(fn (Order $request): int => $request->type === OrderType::Order ? 0 : 1)->values()->all();

        // TG-08: «Получать статус в Telegram» for all requests of this checkout, only while the bot is connected and
        // customer notifications are on; not inside the Mini App, where the requests are bound to the chat already.
        $telegramLink = TelegramMode::active() || $orders[0]->telegram_account_id !== null
            ? null
            : app(TelegramLinkService::class)->orderLink($orders, request()->session());

        return $this->noStore(response()->view('storefront.order-thanks', [
            'seo' => $this->seo(),
            'analytics' => $sendEvents ? $this->analytics($orders) : [],
            'telegramLink' => $telegramLink,
            'order' => $order,
            // TK-06: a guest sees the history by the secret link too.
            'history' => app(ShipmentHistory::class)->block($order),
            'orders' => $orders,
            // LP-16, LP-29: «за заказ будет начислено», by request id; empty while the hints are off.
            'accrualHints' => collect($orders)->mapWithKeys(fn (Order $request): array => [$request->id => app(LoyaltyHints::class)->forOrder($request)])->all(),
            'offerAccount' => $offerAccount,
            'thanksText' => $text !== null && trim($text) !== '' ? $text : __('storefront_sales.thanks.default_'.$order->type->value),
        ]));
    }

    /**
     * SF-47: with a term set (`sales.thanks_link_days`) an older link opens only for the author of the request: signed
     * in, or in the Mini App of the Telegram account it was placed from or that is linked to the author.
     */
    private function linkOpens(Order $order): bool
    {
        $days = app(SalesSettings::class)->thanks_link_days;

        if ($days <= 0 || $order->created_at === null || $order->created_at->greaterThanOrEqualTo(now()->subDays($days))) {
            return true;
        }

        $customer = app(ViewerContext::class)->customer();

        if ($customer !== null && $order->customer_id === $customer->id) {
            return true;
        }

        $accountId = TelegramMode::accountId();

        return $accountId !== null && ($order->telegram_account_id === $accountId
            || ($order->customer_id !== null && TelegramAccount::query()->whereKey($accountId)->value('customer_id') === $order->customer_id));
    }

    /**
     * AN-07, AN-08: the data blocks of the requests that were just placed (the mark is taken here, once): a purchase and a
     * goal for an order or a reservation, only a goal for an inquiry.
     *
     * @param  list<Order>  $orders
     * @return list<array{kind: string, goal: string, json: string}>
     */
    private function analytics(array $orders): array
    {
        $flagged = app(PurchaseFlag::class)->pull(array_map(fn (Order $request): string => $request->uuid, $orders));
        $metrika = app(MetrikaConfig::class);

        if ($flagged === [] || $metrika->counterId() === null) {
            return [];
        }

        $blocks = [];

        foreach ($orders as $request) {
            if (! in_array($request->uuid, $flagged, true)) {
                continue;
            }

            $purchase = $request->type !== OrderType::Inquiry;
            $blocks[] = [
                'kind' => $purchase ? 'purchase' : 'goal',
                'goal' => 'shop_'.$request->type->value,
                'json' => $purchase && $metrika->tracksEcommerce() ? EcommercePayload::encode(app(EcommercePayload::class)->purchase($request)) : 'null',
            ];
        }

        return $blocks;
    }

    /**
     * The head of both «Спасибо» pages: no address with a UUID in the Open Graph tags, no canonical link.
     */
    private function seo(): SeoMeta
    {
        $base = app(SeoBuilder::class)->fallback(__('storefront_sales.thanks.title'), '');

        return new SeoMeta(title: $base->title, ogImage: $base->ogImage, ogUrl: route('order.thanks.session'));
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
