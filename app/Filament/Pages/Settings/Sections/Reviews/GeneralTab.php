<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use App\Enums\ReviewAuthorMode;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Общее» (RV-01, RV-02, RV-05, RV-19, RV-20). Live since the reviews of stage 27.
 */
final class GeneralTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('general')
            ->label(__('reviews.settings.tabs.general'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('reviews'),
                Toggle::make('enabled')
                    ->label(__('reviews.settings.fields.enabled'))
                    ->helperText(__('reviews.settings.hints.enabled')),
                Select::make('author_mode')
                    ->label(__('reviews.settings.fields.author_mode'))
                    ->helperText(__('reviews.settings.hints.author_mode'))
                    ->options(ReviewAuthorMode::options())
                    ->required()
                    ->native(false),
                Toggle::make('require_phone_verified')
                    ->label(__('reviews.settings.fields.require_phone_verified')),
                Toggle::make('guest_phone_enabled')
                    ->label(__('reviews.settings.fields.guest_phone_enabled'))
                    ->helperText(__('reviews.settings.hints.guest_phone_enabled')),
                Toggle::make('show_rating_in_listings')
                    ->label(__('reviews.settings.fields.show_rating_in_listings')),
                Toggle::make('photos_first')
                    ->label(__('reviews.settings.fields.photos_first')),
                Toggle::make('json_ld_enabled')
                    ->label(__('reviews.settings.fields.json_ld_enabled'))
                    ->helperText(__('reviews.settings.hints.json_ld_enabled')),
                TextInput::make('json_ld_min_reviews')
                    ->label(__('reviews.settings.fields.json_ld_min_reviews'))
                    ->numeric()->integer()->minValue(1)->maxValue(1000)->required(),
            ]);
    }
}
