<?php

declare(strict_types=1);

namespace App\Services\Marketing\Composers;

use App\Enums\MailTemplateKey;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingSkipReason;
use App\Enums\PromoType;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\PromoCode;
use App\Services\Marketing\AdContentFactory;
use App\Services\Marketing\AvailablePositions;
use App\Services\Marketing\Contracts\MarketingComposer;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PromoDescription;
use App\Services\Marketing\SystemLinks;
use App\Services\Promo\PersonalPromoIssuer;
use App\Services\Promo\PersonalPromoSpec;
use App\Settings\ReengagementSettings;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * AC-05…AC-08: the abandoned cart reminder at send time.
 */
final class CartReminderComposer implements MarketingComposer
{
    public const CART_PATH = '/cart?from=reminder';

    public const PROMO_PREFIX = 'CART-';

    public function __construct(
        private readonly AvailablePositions $positions,
        private readonly AdContentFactory $content,
        private readonly SystemLinks $links,
        private readonly PersonalPromoIssuer $issuer,
    ) {}

    /** The dedupe key: one reminder per version of a cart and channel. */
    public static function key(int $cartId, int $version, MarketingChannel $channel): string
    {
        return 'cart:'.$cartId.':'.$version.':'.$channel->value;
    }

    public function supports(MarketingMessageKind $kind): bool
    {
        return $kind === MarketingMessageKind::AbandonedCart;
    }

    public function compose(MarketingMessage $message, Customer $customer): MarketingContent|MarketingSkipReason
    {
        $settings = app(ReengagementSettings::class);

        if (! ($message->channel === MarketingChannel::Email ? $settings->abandoned_cart_email : $settings->abandoned_cart_telegram)) {
            return MarketingSkipReason::FeatureDisabled;
        }

        // `ordered`: an order, reservation or inquiry placed since the row was planned, read with the cart (NF-118).
        $cart = $message->subject_id === null ? null : Cart::query()
            ->addSelect(['ordered_id' => Order::query()->select('id')
                ->where('customer_id', $customer->id)->where('created_at', '>=', $message->created_at)->limit(1)])
            ->find($message->subject_id);
        $version = (int) (explode(':', $message->dedupe_key)[2] ?? 0);

        if ($cart === null || $cart->customer_id !== $customer->id || $cart->updated_at?->getTimestamp() !== $version) {
            return MarketingSkipReason::CartChanged;
        }

        if ($cart->getAttribute('ordered_id') !== null) {
            return MarketingSkipReason::Ordered;
        }

        $positions = $this->positions->ofCart($cart, $customer);

        if ($positions === []) {
            return MarketingSkipReason::NothingAvailable;
        }

        if (array_sum(array_column($positions, 'total')) < Money::fromRubles($settings->abandoned_cart_min_total)) {
            return MarketingSkipReason::BelowMinimum;
        }

        $link = $this->links->forKind($message->kind, $message->channel, self::CART_PATH);
        $url = $this->links->url($link);
        $rows = $this->positions->rows($positions, $url);
        $note = ($rows['more'] > 0 ? __('mail_templates.cart.more', ['count' => $rows['more']]).' ' : '').__('mail_templates.cart.price_note');
        $code = $this->promo($message, $customer, $cart, $settings);

        return $this->content->make(
            MailTemplateKey::AbandonedCart,
            ['customer_name' => (string) $customer->name],
            __('mail_templates.cart.button'),
            $url,
            __('mail_templates.cart.telegram_button'),
            $this->links->telegramUrl($link),
            $rows['products'],
            $code === null ? null : PromoDescription::of($code),
            $note,
        );
    }

    public function abandon(MarketingMessage $message): void
    {
        $this->issuer->release($message);
    }

    /**
     * AC-07: a personal code at most once per interval; it goes into the cart when the customer has no code of their own.
     */
    private function promo(MarketingMessage $message, Customer $customer, Cart $cart, ReengagementSettings $settings): ?PromoCode
    {
        if (! $settings->abandoned_cart_promo_enabled) {
            return null;
        }

        $sameReason = substr($message->dedupe_key, 0, (int) strrpos($message->dedupe_key, ':') + 1);
        $recent = MarketingMessage::query()
            ->where('customer_id', $customer->id)
            ->where('kind', MarketingMessageKind::AbandonedCart->value)
            ->where('created_at', '>', now()->subDays($settings->abandoned_cart_promo_interval_days))
            ->where('dedupe_key', 'not like', $sameReason.'%')
            ->whereIn('promo_code_id', PromoCode::query()->select('id')
                ->where(fn ($query) => $query->where('is_active', true)->orWhere('usage_count', '>', 0)))
            ->exists();

        if ($recent) {
            return null;
        }

        $code = $this->issuer->issueForMessage($message, $customer, new PersonalPromoSpec(
            __('mail_templates.batches.abandoned_cart', ['month' => now()->translatedFormat('F Y')]),
            self::PROMO_PREFIX,
            PromoType::tryFrom($settings->abandoned_cart_promo_type) ?? PromoType::Percent,
            $settings->abandoned_cart_promo_value,
            $settings->abandoned_cart_promo_days,
            $settings->abandoned_cart_promo_min_total,
            $settings->abandoned_cart_promo_stackable,
        ));

        if ($code === null) {
            return null;
        }

        // Query builder: `updated_at` is the version of the cart and stays (AC-03).
        DB::table('carts')->where('id', $cart->id)->where('promo_applied_manually', false)
            ->where(fn ($query) => $query->whereNull('promo_code')->orWhere('promo_code', ''))
            ->update(['promo_code' => $code->code]);

        return $code;
    }
}
