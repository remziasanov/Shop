<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Enums\MetrikaPriceMode;
use App\Filament\Support\FeatureStatus;
use App\Services\Analytics\MetrikaConfig;
use App\Services\Consent\ConsentState;
use App\Settings\LegalSettings;
use App\Settings\SeoSettings;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Яндекс Метрика» (AN-01): the counter settings, the warnings (counter pasted by hand in SF-84, cookie banner off) and
 * the paragraph for the privacy policy of an existing shop (NF-78).
 */
final class MetrikaTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T3 flips it. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('metrika')
            ->label(__('marketing.tabs.metrika'))
            ->hidden(! self::isLive())
            ->schema([
                Text::make(__('analytics.warnings.manual_code'))
                    ->color('warning')
                    ->visible(fn (): bool => MetrikaConfig::pastedByHand(app(SeoSettings::class)))
                    ->columnSpanFull(),
                Text::make(__('analytics.warnings.banner_off'))
                    ->color('warning')
                    ->visible(fn (): bool => ! app(LegalSettings::class)->cookie_banner_enabled)
                    ->columnSpanFull(),
                FeatureStatus::make('metrika'),
                Toggle::make('metrika_enabled')->label(__('analytics.fields.metrika_enabled'))->helperText(__('analytics.hints.metrika_enabled'))->live(),
                TextInput::make('metrika_counter_id')
                    ->label(__('analytics.fields.metrika_counter_id'))
                    ->helperText(__('analytics.hints.metrika_counter_id'))
                    ->regex('/^\d{1,12}$/D')
                    ->maxLength(12)
                    ->required(fn (Get $get): bool => (bool) $get('metrika_enabled')),
                Toggle::make('metrika_ecommerce')->label(__('analytics.fields.metrika_ecommerce')),
                Select::make('metrika_price_mode')
                    ->label(__('analytics.fields.metrika_price_mode'))
                    ->helperText(__('analytics.hints.metrika_price_mode'))
                    ->options(collect(MetrikaPriceMode::cases())->mapWithKeys(fn (MetrikaPriceMode $case): array => [$case->value => __('analytics.price_modes.'.$case->value)])->all())
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof MetrikaPriceMode ? $state->value : (string) $state)
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('metrika_webvisor')
                    ->label(__('analytics.fields.metrika_webvisor'))
                    ->helperText(__('analytics.hints.metrika_webvisor')),
                Toggle::make('metrika_miniapp')->label(__('analytics.fields.metrika_miniapp')),
                // CK-08: in the banner mode with categories the counter always waits for the consent; the stored value stays.
                Toggle::make('metrika_require_consent')
                    ->label(__('analytics.fields.metrika_require_consent'))
                    ->helperText(fn (): ?string => app(ConsentState::class)->choiceMode() ? __('cookies.hints.metrika_require_consent') : null)
                    ->disabled(fn (): bool => app(ConsentState::class)->choiceMode())
                    ->formatStateUsing(fn (mixed $state): bool => app(ConsentState::class)->choiceMode() || (bool) $state),
                Section::make(__('analytics.policy.heading'))
                    ->description(__('analytics.policy.check'))
                    ->collapsed()
                    ->columnSpanFull()
                    ->schema([Text::make(__('analytics.policy.paragraph'))]),
            ])
            ->columns(2);
    }
}
