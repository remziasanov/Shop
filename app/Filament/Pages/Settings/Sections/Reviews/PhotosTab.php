<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Фото» (RV-07). Hidden until the feature exists: the owning task switches `isLive()` on.
 */
final class PhotosTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('photos')
            ->label(__('reviews.settings.tabs.photos'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('photos_enabled')
                    ->label(__('reviews.settings.fields.photos_enabled')),
            ]);
    }
}
