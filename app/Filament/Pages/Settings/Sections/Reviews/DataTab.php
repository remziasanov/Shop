<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use App\Enums\ReviewNameFormat;
use App\Enums\ReviewOnAccountDeletion;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Данные» (RV-29). Live since the reviews of stage 27.
 */
final class DataTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('data')
            ->label(__('reviews.settings.tabs.data'))
            ->hidden(! self::isLive())
            ->schema([
                Select::make('author_name_format')
                    ->label(__('reviews.settings.fields.author_name_format'))
                    ->helperText(__('reviews.settings.hints.author_name_format'))
                    ->options(ReviewNameFormat::options())
                    ->required()
                    ->native(false),
                Select::make('on_account_deletion')
                    ->label(__('reviews.settings.fields.on_account_deletion'))
                    ->helperText(__('reviews.settings.hints.on_account_deletion'))
                    ->options(ReviewOnAccountDeletion::options())
                    ->required()
                    ->native(false),
                // RV-29: existing pages are never overwritten, the text to paste is shown here.
                Textarea::make('policy_paragraph')
                    ->label(__('reviews.settings.fields.policy_paragraph'))
                    ->helperText(__('reviews.settings.hints.policy_paragraph'))
                    ->formatStateUsing(fn (): string => __('reviews.privacy.policy_paragraph'))
                    ->rows(8)
                    ->readOnly()
                    ->dehydrated(false),
            ]);
    }
}
