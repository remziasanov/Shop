<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use App\Enums\ReviewRequestConsent;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Напоминание» (RV-26, RV-27). Live since the reviews of stage 27.
 */
final class ReminderTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('reminder')
            ->label(__('reviews.settings.tabs.reminder'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('review_requests'),
                Toggle::make('requests_enabled')
                    ->label(__('reviews.settings.fields.requests_enabled'))
                    ->helperText(__('reviews.settings.hints.requests_enabled')),
                TextInput::make('request_days')
                    ->label(__('reviews.settings.fields.request_days'))
                    ->numeric()->integer()->minValue(1)->maxValue(60)->required(),
                Toggle::make('request_mail')
                    ->label(__('reviews.settings.fields.request_mail')),
                Toggle::make('request_telegram')
                    ->label(__('reviews.settings.fields.request_telegram')),
                Select::make('request_consent')
                    ->label(__('reviews.settings.fields.request_consent'))
                    ->helperText(__('reviews.settings.hints.request_consent'))
                    ->options(ReviewRequestConsent::options())
                    ->required()
                    ->native(false),
            ]);
    }
}
