<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use App\Enums\ReviewNameFormat;
use App\Enums\ReviewOnAccountDeletion;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Данные» (RV-29). Hidden until the feature exists: the owning task switches `isLive()` on.
 */
final class DataTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('data')
            ->label(__('reviews.settings.tabs.data'))
            ->hidden(! self::isLive())
            ->schema([
                Select::make('author_name_format')
                    ->label(__('reviews.settings.fields.author_name_format'))
                    ->options(ReviewNameFormat::options())
                    ->required()
                    ->native(false),
                Select::make('on_account_deletion')
                    ->label(__('reviews.settings.fields.on_account_deletion'))
                    ->options(ReviewOnAccountDeletion::options())
                    ->required()
                    ->native(false),
            ]);
    }
}
