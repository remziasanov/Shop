<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Models\Page;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\Cache;

/**
 * The checkbox of the storefront (SB-04): its text and the link to the consent page. Read from the cached settings; the
 * page address is queried only when a page is chosen and consent is on.
 */
final class ConsentPage
{
    public const CACHE_SECONDS = 600;

    public function __construct(private readonly MarketingFeatures $features) {}

    /**
     * @return array{text: string, url: string|null}|null null while the consent switch is off
     */
    public function checkbox(): ?array
    {
        if (! $this->features->consent()) {
            return null;
        }

        $settings = app(ReengagementSettings::class);

        return ['text' => $settings->consent_label, 'url' => $this->url($settings)];
    }

    /** NF-118: the address is cached, so a form costs no extra query. A saved change makes a new text version. */
    private function url(ReengagementSettings $settings): ?string
    {
        $id = $settings->consent_page_id;

        if ($id === null) {
            return null;
        }

        $slug = Cache::remember('marketing:consent-page:'.$id.':'.$settings->consent_text_id, self::CACHE_SECONDS,
            fn (): string => (string) Page::query()->whereKey($id)->where('is_active', true)->value('slug'));

        return $slug !== '' ? route('page.show', $slug) : null;
    }
}
