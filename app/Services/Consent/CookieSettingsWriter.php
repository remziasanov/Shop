<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\AuditAction;
use App\Enums\CookieBannerMode;
use App\Services\Users\AuditLogger;
use App\Settings\LegalSettings;

/**
 * CK-15, CK-16: prepares the cookie settings before they are saved and records the change of the mode or the texts in
 * the journal (without the texts).
 */
final class CookieSettingsWriter
{
    private const AUDITED = ['cookie_banner_enabled', 'cookie_banner_text', 'cookie_mode', 'cookie_choice_text', 'cookie_necessary_text', 'cookie_analytics_text', 'cookie_marketing_text', 'cookie_journal_enabled'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  form data
     * @return array<string, mixed>
     */
    public function prepare(array $data): array
    {
        if (array_key_exists('cookie_mode', $data) && ! $data['cookie_mode'] instanceof CookieBannerMode) {
            $data['cookie_mode'] = CookieBannerMode::tryFrom((string) $data['cookie_mode']) ?? CookieBannerMode::Simple;
        }

        if (array_key_exists('cookie_cleanup_names', $data)) {
            $data['cookie_cleanup_names'] = CookieSettings::normalizeNames((array) $data['cookie_cleanup_names']);
        }

        foreach (['cookie_choice_days' => [CookieSettings::CHOICE_DAYS_MIN, CookieSettings::CHOICE_DAYS_MAX], 'cookie_journal_days' => [CookieSettings::JOURNAL_DAYS_MIN, CookieSettings::JOURNAL_DAYS_MAX]] as $name => [$min, $max]) {
            if (array_key_exists($name, $data)) {
                $data[$name] = min($max, max($min, (int) $data[$name]));
            }
        }

        // CK-15: the journal section and the cleanup work once it was ever on.
        if (($data['cookie_journal_enabled'] ?? false) === true) {
            $data['cookie_journal_seen'] = true;
        }

        return $data;
    }

    /**
     * @return array<string, mixed> the audited values as they are now
     */
    public function snapshot(): array
    {
        $legal = app(LegalSettings::class);
        $values = [];

        foreach (self::AUDITED as $name) {
            $values[$name] = $legal->{$name};
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $before  {@see snapshot()} before saving
     */
    public function audit(array $before): void
    {
        $changed = [];

        foreach ($this->snapshot() as $name => $value) {
            if (($before[$name] ?? null) !== $value) {
                $changed[] = $name;
            }
        }

        if ($changed !== []) {
            $this->audit->record(AuditAction::CookieSettingsChanged, subject: null, data: ['fields' => $changed, 'mode' => app(LegalSettings::class)->cookie_mode->value]);
        }
    }
}
