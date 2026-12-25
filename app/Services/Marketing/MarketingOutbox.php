<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Models\Customer;
use App\Models\MarketingMessage;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Adds one row to the queue of advertising messages (ML-01). The dedupe key makes a repeated call harmless (NF-119).
 */
final class MarketingOutbox
{
    public function __construct(
        private readonly MarketingFeatures $features,
        private readonly MarketingEligibility $eligibility,
    ) {}

    /**
     * @param  array{mailing_id?: int, subject_type?: string, subject_id?: int, promo_code_id?: int, not_before?: CarbonInterface}  $extra
     * @return MarketingMessage|null null when the feature is off, the customer may not be written to, or the key exists
     */
    public function enqueue(MarketingMessageKind $kind, MarketingChannel $channel, Customer $customer, string $dedupeKey, array $extra = []): ?MarketingMessage
    {
        if (! $this->features->isEnabled($kind) || $this->eligibility->check($customer, $channel) !== null) {
            return null;
        }

        if (MarketingMessage::query()->where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        try {
            return MarketingMessage::query()->create($extra + [
                'kind' => $kind,
                'channel' => $channel,
                'customer_id' => $customer->id,
                'dedupe_key' => mb_substr($dedupeKey, 0, 80),
                'priority' => $kind->priority(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
