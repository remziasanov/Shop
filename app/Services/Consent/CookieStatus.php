<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieBannerMode;
use App\Enums\CookieCategory;
use App\Services\Analytics\MetrikaConfig;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Settings\SeoSettings;

/**
 * CK-16: what works now and what to check, shown above the cookie block of the settings.
 */
final class CookieStatus
{
    /** The default texts carry this mark until someone rewrites them. */
    public const UNCHECKED_MARK = 'Проверить этот текст у юриста';

    public function summary(): string
    {
        $legal = app(LegalSettings::class);
        $seo = app(SeoSettings::class);
        $marketing = app(MarketingSettings::class);
        $lines = [__('cookies.admin.status_mode', ['mode' => $legal->cookie_mode->label()])];

        if (! $legal->cookie_banner_enabled) {
            $lines[] = __('cookies.admin.status_banner_off');
        }

        $code = [];

        foreach ([['status_head', $seo->head_code, $seo->head_code_category], ['status_body', $seo->body_code, $seo->body_code_category]] as [$field, $text, $category]) {
            /** @var CookieCategory $category */
            if (trim((string) $text) !== '') {
                $code[] = __('cookies.admin.status_code_item', ['field' => __('cookies.admin.'.$field), 'category' => $category->label()]);
            }
        }

        $lines[] = $code === [] ? __('cookies.admin.status_code_none') : __('cookies.admin.status_code', ['list' => implode(', ', $code)]);
        $lines[] = __($marketing->metrika_enabled && filled($marketing->metrika_counter_id) ? 'cookies.admin.status_metrika' : 'cookies.admin.status_metrika_none');

        return implode(' ', $lines);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        $legal = app(LegalSettings::class);
        $warnings = [];

        if (MetrikaConfig::pastedByHand(app(SeoSettings::class))) {
            $warnings[] = __('cookies.admin.warn_manual_metrika');
        }

        if ($legal->cookie_mode === CookieBannerMode::Choice && ! $legal->cookie_banner_enabled) {
            $warnings[] = __('cookies.admin.warn_banner_off');
        }

        foreach ([$legal->cookie_choice_text, $legal->cookie_necessary_text, $legal->cookie_analytics_text, $legal->cookie_marketing_text] as $text) {
            if (str_contains($text, self::UNCHECKED_MARK)) {
                $warnings[] = __('cookies.admin.warn_texts');

                break;
            }
        }

        return $warnings;
    }
}
