<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingConsentAction;
use App\Models\Customer;
use App\Models\MarketingConsent;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\Cache;

/**
 * SB-08, SB-14: the numbers of the «Согласие» tab. Counts only, cached for 5 minutes.
 */
final class ConsentSummary
{
    public const CACHE_KEY = 'marketing:consent-summary';

    public const CACHE_SECONDS = 300;

    /**
     * @return array{email: int, telegram: int, both: int, refused: int, undeliverable: int, old_text: int}
     */
    public function get(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function (): array {
            // Read only: opening the page must not create a version.
            $current = (int) app(ReengagementSettings::class)->consent_text_id;

            return [
                'email' => Customer::query()->whereNotNull('marketing_email_at')->count(),
                'telegram' => Customer::query()->whereNotNull('marketing_telegram_at')->count(),
                'both' => Customer::query()->whereNotNull('marketing_email_at')->whereNotNull('marketing_telegram_at')->count(),
                'refused' => MarketingConsent::query()->where('action', MarketingConsentAction::Revoked->value)->where('created_at', '>=', now()->subDays(30))->count(),
                'undeliverable' => Customer::query()->whereNotNull('marketing_email_failed_at')->count(),
                'old_text' => Customer::query()
                    ->where(fn ($query) => $query->whereNotNull('marketing_email_at')->orWhereNotNull('marketing_telegram_at'))
                    ->whereHas('marketingConsents', fn ($query) => $query->where('action', MarketingConsentAction::Granted->value)->where('consent_text_id', '<', $current))
                    ->whereDoesntHave('marketingConsents', fn ($query) => $query->where('consent_text_id', $current))
                    ->count(),
            ];
        });
    }
}
