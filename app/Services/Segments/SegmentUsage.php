<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\MailingStatus;
use App\Enums\PromoBatchStatus;
use App\Enums\TriggerChain;
use App\Models\CustomerSegment;
use App\Models\Mailing;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Settings\ReengagementSettings;

/**
 * Where a segment is used (SG-13): codes, batches that still make codes, chains that are switched on and mailings that
 * are prepared, sending or paused.
 */
final class SegmentUsage
{
    /**
     * @return list<string> Russian descriptions, empty when the segment can be deleted
     */
    public function of(CustomerSegment $segment): array
    {
        $uses = [];
        $codes = PromoCode::query()->where('segment_id', $segment->id)->count();

        if ($codes > 0) {
            $uses[] = __('segments.usage.codes', ['count' => $codes]);
        }

        $batches = PromoCodeBatch::query()->where('status', '!=', PromoBatchStatus::Done->value)->get(['id', 'name', 'template'])
            ->filter(fn (PromoCodeBatch $batch): bool => (int) ($batch->template['segment_id'] ?? 0) === $segment->id);

        foreach ($batches as $batch) {
            $uses[] = __('segments.usage.batch', ['name' => $batch->name]);
        }

        foreach ($this->chains($segment->id) as $chain) {
            $uses[] = __('segments.usage.chain', ['name' => $chain->label()]);
        }

        foreach (Mailing::query()->where('segment_id', $segment->id)->whereIn('status', self::activeMailingStatuses())->pluck('name') as $name) {
            $uses[] = __('segments.usage.mailing', ['name' => $name]);
        }

        return $uses;
    }

    /**
     * @return list<TriggerChain>
     */
    public function chains(int $segmentId): array
    {
        $settings = app(ReengagementSettings::class);

        if (! $settings->chains_enabled) {
            return [];
        }

        return array_values(array_filter(TriggerChain::cases(), fn (TriggerChain $chain): bool => $settings->{'chain_'.$chain->value.'_enabled'}
            && (int) ($settings->chain_options[$chain->value]['segment_id'] ?? 0) === $segmentId));
    }

    /**
     * @return list<string>
     */
    public static function activeMailingStatuses(): array
    {
        return [MailingStatus::Preparing->value, MailingStatus::Sending->value, MailingStatus::Paused->value];
    }
}
