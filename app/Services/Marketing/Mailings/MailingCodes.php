<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingPromoMode;
use App\Enums\MarketingMessageStatus;
use App\Enums\PromoType;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use App\Models\PromoCode;
use App\Services\Promo\PersonalPromoSpec;
use App\Services\Promo\PromoBatchService;
use App\Services\Promo\PromoCodeNormalizer;

/**
 * The personal codes of a mailing (ML-19, ML-22).
 */
final class MailingCodes
{
    public function spec(Mailing $mailing): PersonalPromoSpec
    {
        $params = $mailing->promo_params ?? [];
        $prefix = rtrim(substr(PromoCodeNormalizer::normalize($mailing->code), 0, PromoBatchService::MAX_PREFIX - 1), '-').'-';

        return new PersonalPromoSpec(
            mb_substr(__('mailings.batch', ['name' => $mailing->name]), 0, 255),
            $mailing->promo_mode === MailingPromoMode::Personal ? $prefix : '',
            PromoType::tryFrom((string) ($params['type'] ?? '')) ?? PromoType::Percent,
            isset($params['value']) ? (string) $params['value'] : null,
            (int) ($params['days'] ?? 14),
            isset($params['min_total']) ? (string) $params['min_total'] : null,
            (bool) ($params['stackable'] ?? false),
        );
    }

    /**
     * Switches off the personal codes of messages that will never be sent, unless a message of the same mailing carries
     * the code or it was used. One statement for any number of rows.
     */
    public function deactivateUnsent(int $mailingId): int
    {
        $codes = fn (MarketingMessageStatus ...$statuses) => MarketingMessage::query()->select('promo_code_id')
            ->where('mailing_id', $mailingId)->whereNotNull('promo_code_id')
            ->whereIn('status', array_map(fn (MarketingMessageStatus $status): string => $status->value, $statuses));

        return PromoCode::query()
            ->whereNotNull('customer_id')
            ->where('usage_count', 0)
            ->where('is_active', true)
            ->whereIn('id', $codes(MarketingMessageStatus::Cancelled, MarketingMessageStatus::Skipped, MarketingMessageStatus::Failed))
            ->whereNotIn('id', $codes(MarketingMessageStatus::Queued, MarketingMessageStatus::Sending, MarketingMessageStatus::Sent, MarketingMessageStatus::Unknown))
            ->update(['is_active' => false]);
    }
}
