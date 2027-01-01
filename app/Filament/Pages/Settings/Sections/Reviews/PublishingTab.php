<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use App\Enums\ReviewPublishMode;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Публикация» (RV-06, RV-09…RV-11, RV-13). Live since the reviews of stage 27.
 */
final class PublishingTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('publishing')
            ->label(__('reviews.settings.tabs.publishing'))
            ->hidden(! self::isLive())
            ->schema([
                Select::make('publish_mode')
                    ->label(__('reviews.settings.fields.publish_mode'))
                    ->helperText(__('reviews.settings.hints.publish_mode'))
                    ->options(ReviewPublishMode::options())
                    ->required()
                    ->native(false),
                Toggle::make('photos_need_moderation')
                    ->label(__('reviews.settings.fields.photos_need_moderation')),
                Toggle::make('text_required')
                    ->label(__('reviews.settings.fields.text_required')),
                TextInput::make('edit_window_minutes')
                    ->label(__('reviews.settings.fields.edit_window_minutes'))
                    ->numeric()->integer()->minValue(0)->maxValue(1440)->required()
                    ->helperText(__('reviews.settings.hints.edit_window_minutes')),
                Textarea::make('stop_words')
                    ->label(__('reviews.settings.fields.stop_words'))
                    ->rows(6)
                    ->helperText(__('reviews.settings.hints.stop_words')),
                Textarea::make('reject_reasons')
                    ->label(__('reviews.settings.fields.reject_reasons'))
                    ->rows(6)
                    ->helperText(__('reviews.settings.hints.reject_reasons')),
            ]);
    }
}
