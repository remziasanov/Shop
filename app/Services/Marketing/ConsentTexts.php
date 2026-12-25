<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Models\MarketingConsentText;
use App\Models\Page;
use App\Settings\ReengagementSettings;

/**
 * Versions of the consent wording (SB-08): the checkbox label plus the consent page and a hash of its text. A new
 * version is created when the settings are saved with a changed label, page or page text; old rows stay.
 */
final class ConsentTexts
{
    public function __construct(private readonly ReengagementState $state) {}

    /** The version a new consent refers to. */
    public function currentId(): int
    {
        $id = app(ReengagementSettings::class)->consent_text_id;

        return $id ?? $this->sync()->id;
    }

    public function sync(): MarketingConsentText
    {
        $settings = app(ReengagementSettings::class);
        $page = $settings->consent_page_id !== null ? Page::query()->find($settings->consent_page_id) : null;
        $label = trim($settings->consent_label);
        $hash = $page !== null ? $this->hash($page) : null;

        $latest = MarketingConsentText::query()->latest('id')->first();

        if ($latest === null || $latest->label !== $label || $latest->page_id !== $page?->id || $latest->page_hash !== $hash) {
            $latest = MarketingConsentText::query()->create(['label' => $label, 'page_id' => $page?->id, 'page_hash' => $hash]);
        }

        if ($settings->consent_text_id !== $latest->id) {
            $this->state->write(['consent_text_id' => $latest->id]);
        }

        return $latest;
    }

    private function hash(Page $page): string
    {
        return hash('sha256', (string) json_encode([$page->title, $page->content, $page->blocks]));
    }
}
