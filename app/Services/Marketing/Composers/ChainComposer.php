<?php

declare(strict_types=1);

namespace App\Services\Marketing\Composers;

use App\Enums\MailingPromoMode;
use App\Enums\MailTemplateKey;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingSkipReason;
use App\Enums\TriggerChain;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\PromoCode;
use App\Services\Marketing\AdContentFactory;
use App\Services\Marketing\AvailablePositions;
use App\Services\Marketing\ChainOptions;
use App\Services\Marketing\Contracts\MarketingComposer;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PromoDescription;
use App\Services\Marketing\SystemLinks;
use App\Services\Promo\PersonalPromoIssuer;
use App\Services\Segments\CountedOrders;
use App\Services\Segments\SegmentMembers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * TC-06, TC-08: the three chains at send time.
 */
final class ChainComposer implements MarketingComposer
{
    public const CATALOG_PATH = '/catalog';

    /** «Повторите заказ»: sends the signed-in customer to the page of their last completed order. */
    public const REPEAT_PATH = '/account/repeat-order';

    private const PREFIXES = ['welcome' => 'HELLO-', 'winback' => 'BACK-', 'repeat' => 'AGAIN-'];

    public function __construct(
        private readonly AvailablePositions $positions,
        private readonly AdContentFactory $content,
        private readonly SystemLinks $links,
        private readonly PersonalPromoIssuer $issuer,
        private readonly SegmentMembers $segments,
    ) {}

    public function supports(MarketingMessageKind $kind): bool
    {
        return $kind->chain() !== null;
    }

    public function compose(MarketingMessage $message, Customer $customer): MarketingContent|MarketingSkipReason
    {
        $chain = $message->kind->chain();
        $key = MailTemplateKey::forKind($message->kind);

        if ($chain === null || $key === null) {
            return MarketingSkipReason::NoContent;
        }

        $options = ChainOptions::for($chain);

        if (! in_array($message->channel, $options->channels, true)) {
            return MarketingSkipReason::FeatureDisabled;
        }

        $order = null;

        if ($chain !== TriggerChain::Welcome) {
            // SG-03: the order must still count (its date is that of CountedOrders) and nothing came after it; one
            // query (NF-118).
            $order = $message->subject_id === null ? null : Order::query()
                ->select('orders.*')->selectRaw(CountedOrders::DATE.' as counted_at')
                ->addSelect(['later_id' => DB::table('orders as later')->select('later.id')
                    ->whereColumn('later.customer_id', 'orders.customer_id')
                    ->whereColumn('later.id', '>', 'orders.id')
                    ->whereNull('later.deleted_at')
                    ->limit(1)])
                ->where('orders.customer_id', $customer->id)
                ->tap(fn (Builder $query) => CountedOrders::constrain($query->getQuery()))
                ->find($message->subject_id);

            if ($order === null || $order->getAttribute('later_id') !== null) {
                return MarketingSkipReason::ConditionNotMet;
            }
        }

        if ($options->segmentId !== null && ! $this->segments->contains($options->segmentId, $customer->id)) {
            return MarketingSkipReason::NotInSegment;
        }

        $path = $chain === TriggerChain::Repeat ? self::REPEAT_PATH : self::CATALOG_PATH;
        $link = $this->links->forKind($message->kind, $message->channel, $path);
        $url = $this->links->url($link);
        $products = [];

        if ($chain === TriggerChain::Repeat) {
            $products = $this->positions->rows($this->positions->ofOrder($order, $customer), $url)['products'];

            if ($products === []) {
                return MarketingSkipReason::NothingAvailable;
            }
        }

        $code = null;

        if ($options->promoMode === MailingPromoMode::Shared) {
            $code = $options->promoCodeId === null ? null : PromoCode::query()->find($options->promoCodeId);

            if ($code === null || ! self::usable($code)) {
                return MarketingSkipReason::PromoUnavailable;
            }
        } elseif ($options->promoMode === MailingPromoMode::Personal) {
            $code = $this->issuer->issueForMessage($message, $customer, $options->promoSpec(
                __('mail_templates.batches.'.$message->kind->value, ['month' => now()->translatedFormat('F Y')]),
                self::PREFIXES[$chain->value],
            ));
        }

        $since = $order === null ? null : CarbonImmutable::parse((string) $order->getAttribute('counted_at'));

        return $this->content->make(
            $key,
            [
                'customer_name' => (string) $customer->name,
                'order_number' => (string) $order?->number,
                'days_since_order' => $since === null ? '' : (string) (int) $since->diffInDays(now()),
            ],
            __('mail_templates.chains.'.$chain->value.'.button'),
            $url,
            __('mail_templates.chains.'.$chain->value.'.telegram_button'),
            $this->links->telegramUrl($link),
            $products,
            $code === null ? null : PromoDescription::of($code),
        );
    }

    public function abandon(MarketingMessage $message): void
    {
        $this->issuer->release($message);
    }

    /** TC-08: a shared code that is switched off, over or used up stops the messages. */
    public static function usable(PromoCode $code): bool
    {
        return $code->is_active && $code->customer_id === null
            && ($code->starts_at === null || $code->starts_at->lte(now()))
            && ($code->ends_at === null || $code->ends_at->gte(now()))
            && ($code->usage_limit === null || $code->usage_count < $code->usage_limit);
    }
}
