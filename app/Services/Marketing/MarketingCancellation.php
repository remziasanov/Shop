<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Models\MarketingMessage;
use App\Services\Promo\PersonalPromoIssuer;

/**
 * TC-06: switching off the cart reminder or a chain cancels its queued messages. Mailings wait instead (ML-13).
 */
final class MarketingCancellation
{
    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly MarketingComposers $composers,
        private readonly PersonalPromoIssuer $issuer,
    ) {}

    /** @return int rows cancelled */
    public function cancelSwitchedOff(): int
    {
        $cancelled = 0;

        foreach (MarketingMessageKind::cases() as $kind) {
            if ($kind === MarketingMessageKind::Mailing || $this->features->isEnabled($kind)) {
                continue;
            }

            $queued = MarketingMessage::query()->where('kind', $kind->value)->where('status', MarketingMessageStatus::Queued->value);
            $coded = $this->issuer->mayHoldCode(clone $queued)->get();
            $cancelled += $queued->update(['status' => MarketingMessageStatus::Cancelled->value]);
            $coded->each(fn (MarketingMessage $message) => $this->composers->for($kind)?->abandon($message));
        }

        return $cancelled;
    }
}
