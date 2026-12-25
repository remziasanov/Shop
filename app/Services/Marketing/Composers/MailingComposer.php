<?php

declare(strict_types=1);

namespace App\Services\Marketing\Composers;

use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingSkipReason;
use App\Models\Customer;
use App\Models\MarketingMessage;
use App\Models\PromoCode;
use App\Services\Marketing\Contracts\MarketingComposer;
use App\Services\Marketing\Mailings\MailingCodes;
use App\Services\Marketing\Mailings\MailingLinks;
use App\Services\Marketing\Mailings\MailingRenderer;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingDeferred;
use App\Services\Marketing\PromoDescription;
use App\Services\Promo\PersonalPromoIssuer;

/**
 * ML-06, ML-22: a mailing message at send time. A mailing that is not sending keeps its rows waiting.
 */
final class MailingComposer implements MarketingComposer
{
    public function __construct(
        private readonly MailingRenderer $renderer,
        private readonly MailingLinks $links,
        private readonly MailingCodes $codes,
        private readonly PersonalPromoIssuer $issuer,
    ) {}

    public function supports(MarketingMessageKind $kind): bool
    {
        return $kind === MarketingMessageKind::Mailing;
    }

    public function compose(MarketingMessage $message, Customer $customer): MarketingContent|MarketingSkipReason|MarketingDeferred
    {
        // The row the sender has just read to check the term of sending, not a second query (NF-118).
        $mailing = $message->mailing;

        if ($mailing === null) {
            return MarketingSkipReason::NoContent;
        }

        if ($mailing->status !== MailingStatus::Sending) {
            return new MarketingDeferred;
        }

        if (! in_array($message->channel->value, $mailing->channels, true)) {
            return MarketingSkipReason::FeatureDisabled;
        }

        $code = null;

        if ($mailing->promo_mode === MailingPromoMode::Shared) {
            $code = $mailing->promo_code_id === null ? null : PromoCode::query()->find($mailing->promo_code_id);

            if ($code === null || ! ChainComposer::usable($code)) {
                return MarketingSkipReason::PromoUnavailable;
            }
        } elseif ($mailing->promo_mode === MailingPromoMode::Personal) {
            $code = $this->issuer->issueForMessage($message, $customer, $this->codes->spec($mailing));

            // The text may name the code, so without a usable one the letter does not go.
            if ($code === null) {
                return MarketingSkipReason::PromoUnavailable;
            }
        }

        return $this->renderer->content(
            $mailing,
            $customer,
            $message->channel,
            $code === null ? null : PromoDescription::of($code),
            $this->links->of($mailing, $message->channel),
        );
    }

    public function abandon(MarketingMessage $message): void
    {
        $this->issuer->release($message);
    }
}
