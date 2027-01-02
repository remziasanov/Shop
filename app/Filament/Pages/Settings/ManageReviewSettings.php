<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\AuditAction;
use App\Enums\ReviewAuthorMode;
use App\Enums\ReviewNameFormat;
use App\Enums\ReviewOnAccountDeletion;
use App\Enums\ReviewPublishMode;
use App\Enums\ReviewRequestConsent;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Reviews\DataTab;
use App\Filament\Pages\Settings\Sections\Reviews\GeneralTab;
use App\Filament\Pages\Settings\Sections\Reviews\NotificationsTab;
use App\Filament\Pages\Settings\Sections\Reviews\PhotosTab;
use App\Filament\Pages\Settings\Sections\Reviews\PublishingTab;
use App\Filament\Pages\Settings\Sections\Reviews\ReminderTab;
use App\Services\Reviews\ReviewModeration;
use App\Services\Users\AuditLogger;
use App\Settings\ReviewSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * Settings → «Отзывы» (NF-89). Every tab is a class of its own in Sections/Reviews. A tab stays hidden until its
 * feature exists (`isLive()`; stored values are kept: hidden fields are not saved), and while no tab is live the page is
 * neither in the menu nor open by its address.
 */
class ManageReviewSettings extends SettingsPage
{
    use AdminOnlySettingsPage {
        canAccess as canAccessByRights;
    }

    /** The tabs in display order. */
    public const TABS = [GeneralTab::class, PublishingTab::class, PhotosTab::class, NotificationsTab::class, ReminderTab::class, DataTab::class];

    protected static string $settings = ReviewSettings::class;

    protected static string $translationKey = 'reviews';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 65;

    public static function getNavigationLabel(): string
    {
        return __('reviews.settings.title');
    }

    public function getTitle(): string
    {
        return __('reviews.settings.title');
    }

    public static function hasLiveTab(): bool
    {
        foreach (self::TABS as $tab) {
            if ($tab::isLive()) {
                return true;
            }
        }

        return false;
    }

    public static function canAccess(): bool
    {
        return static::hasLiveTab() && static::canAccessByRights();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::hasLiveTab() && parent::shouldRegisterNavigation();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('reviews')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * The lists are edited as one value per line.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (['stop_words', 'reject_reasons'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = implode("\n", (array) $data[$key]);
            }
        }

        return $data;
    }

    /**
     * Converts the form values to the property types. Only the fields of visible tabs are in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $enums = [
            'author_mode' => ReviewAuthorMode::class,
            'publish_mode' => ReviewPublishMode::class,
            'request_consent' => ReviewRequestConsent::class,
            'author_name_format' => ReviewNameFormat::class,
            'on_account_deletion' => ReviewOnAccountDeletion::class,
        ];

        foreach ($enums as $key => $enum) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = $enum::from($data[$key]);
            }
        }

        foreach (['edit_window_minutes', 'json_ld_min_reviews', 'request_days'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (int) $data[$key];
            }
        }

        foreach (['stop_words', 'reject_reasons'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $this->lines((string) $data[$key]);
            }
        }

        if (count($data['stop_words'] ?? []) > 200) {
            throw ValidationException::withMessages(['data.stop_words' => __('reviews.settings.errors.stop_words_limit')]);
        }

        if (array_key_exists('reject_reasons', $data) && $data['reject_reasons'] === []) {
            throw ValidationException::withMessages(['data.reject_reasons' => __('reviews.settings.errors.reject_reasons_required')]);
        }

        foreach ($data['reject_reasons'] ?? [] as $reason) {
            if (mb_strlen($reason) > ReviewModeration::REASON_MAX) {
                throw ValidationException::withMessages(['data.reject_reasons' => __('reviews.errors.reason_long', ['max' => ReviewModeration::REASON_MAX])]);
            }
        }

        // RV-26: only requests completed since the reminders began to act are reminded about, so switching reviews or
        // reminders on again moves the moment.
        $settings = app(ReviewSettings::class);
        $acted = $settings->enabled && $settings->requests_enabled;
        $acts = ($data['enabled'] ?? $settings->enabled) && ($data['requests_enabled'] ?? $settings->requests_enabled);

        if ($acts && ! $acted) {
            $data['requests_since'] = now()->toIso8601String();
        }

        return $data;
    }

    /**
     * RB-12: a change of this page goes to the journal, without the values.
     */
    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(AuditAction::ReviewSettingsChanged);
    }

    /**
     * @return list<string> the non-empty lines, trimmed and unique
     */
    private function lines(string $text): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', preg_split('/\R/u', $text) ?: []),
            fn (string $line): bool => $line !== '',
        )));
    }
}
