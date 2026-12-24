<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reviews;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Уведомления» (RV-24, RV-25). Hidden until the feature exists: the owning task switches `isLive()` on.
 */
final class NotificationsTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('notifications')
            ->label(__('reviews.settings.tabs.notifications'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('notify_shop_mail')
                    ->label(__('reviews.settings.fields.notify_shop_mail')),
                Toggle::make('notify_shop_telegram')
                    ->label(__('reviews.settings.fields.notify_shop_telegram')),
                Toggle::make('notify_only_pending')
                    ->label(__('reviews.settings.fields.notify_only_pending')),
                Toggle::make('notify_author_published')
                    ->label(__('reviews.settings.fields.notify_author_published')),
                Toggle::make('notify_author_rejected')
                    ->label(__('reviews.settings.fields.notify_author_rejected')),
                Toggle::make('notify_author_reply')
                    ->label(__('reviews.settings.fields.notify_author_reply')),
            ]);
    }
}
