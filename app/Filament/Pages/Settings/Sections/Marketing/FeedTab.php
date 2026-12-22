<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Enums\FeedAdultMode;
use App\Enums\FeedCategoryMode;
use App\Services\Catalog\CategoryTree;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Товарный фид» (FD-02). Stage 25 T2 builds the feed, adds the state and «Собрать сейчас» (FD-12) and makes `isLive()` return true.
 */
final class FeedTab
{
    /** Whether the feature exists: until then the tab is hidden. Stage 25 T2 flips it. */
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('feed')
            ->label(__('marketing.tabs.feed'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('feed_enabled')->label(__('feed.fields.feed_enabled'))->columnSpanFull(),
                Select::make('feed_category_mode')
                    ->label(__('feed.fields.feed_category_mode'))
                    ->options(FeedCategoryMode::options())
                    ->required()->native(false)->live(),
                Select::make('feed_category_ids')
                    ->label(__('feed.fields.feed_category_ids'))
                    ->helperText(__('feed.hints.feed_category_ids'))
                    ->multiple()
                    ->options(fn (): array => app(CategoryTree::class)->options())
                    ->visible(fn (Get $get): bool => self::modeOf($get('feed_category_mode')) !== FeedCategoryMode::All),
                Toggle::make('feed_in_stock_only')->label(__('feed.fields.feed_in_stock_only')),
                Toggle::make('feed_with_photo_only')->label(__('feed.fields.feed_with_photo_only')),
                Select::make('feed_adult_mode')
                    ->label(__('feed.fields.feed_adult_mode'))
                    ->options(FeedAdultMode::options())
                    ->required()->native(false),
                Select::make('feed_interval_hours')
                    ->label(__('feed.fields.feed_interval_hours'))
                    ->options(collect([1, 3, 6, 12, 24])
                        ->mapWithKeys(fn (int $hours): array => [$hours => __('feed.interval', ['hours' => $hours])])
                        ->all())
                    ->required()->native(false),
                Toggle::make('feed_delivery')->label(__('feed.fields.feed_delivery')),
                Toggle::make('feed_pickup')->label(__('feed.fields.feed_pickup')),
                TextInput::make('feed_sales_notes')->label(__('feed.fields.feed_sales_notes'))->maxLength(50),
                TextInput::make('feed_company_name')
                    ->label(__('feed.fields.feed_company_name'))
                    ->helperText(__('feed.hints.feed_company_name'))
                    ->maxLength(100),
            ])
            ->columns(2);
    }

    private static function modeOf(mixed $state): FeedCategoryMode
    {
        return $state instanceof FeedCategoryMode ? $state : (FeedCategoryMode::tryFrom((string) $state) ?? FeedCategoryMode::All);
    }
}
