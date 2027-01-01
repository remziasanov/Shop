<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Content;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Блог» (NF-97, BL-01). The blog exists, so the tab is shown.
 */
final class BlogTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('blog')
            ->label(__('blocks.settings.tabs.blog'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('blog'),
                Toggle::make('blog_enabled')
                    ->label(__('blocks.settings.fields.blog_enabled'))
                    ->helperText(__('blocks.settings.hints.blog_enabled')),
                TextInput::make('blog_title')->label(__('blocks.settings.fields.blog_title'))->required()->maxLength(100),
                Textarea::make('blog_intro')->label(__('blocks.settings.fields.blog_intro'))->rows(3)->maxLength(500),
                TextInput::make('blog_per_page')
                    ->label(__('blocks.settings.fields.blog_per_page'))
                    ->numeric()->integer()->minValue(6)->maxValue(48)->required(),
                Toggle::make('blog_show_date')->label(__('blocks.settings.fields.blog_show_date')),
                Toggle::make('blog_show_author')->label(__('blocks.settings.fields.blog_show_author')),
                TextInput::make('blog_default_author')->label(__('blocks.settings.fields.blog_default_author'))->maxLength(100),
                TextInput::make('blog_related_count')
                    ->label(__('blocks.settings.fields.blog_related_count'))
                    ->numeric()->integer()->minValue(0)->maxValue(6)->required(),
                Toggle::make('blog_rss_enabled')->label(__('blocks.settings.fields.blog_rss_enabled'))->helperText(__('blocks.settings.hints.blog_rss_enabled')),
                TextInput::make('blog_rss_count')
                    ->label(__('blocks.settings.fields.blog_rss_count'))
                    ->numeric()->integer()->minValue(5)->maxValue(50)->required(),
                Toggle::make('blog_rss_full_text')->label(__('blocks.settings.fields.blog_rss_full_text')),
                TextInput::make('blog_meta_title')->label(__('blocks.settings.fields.blog_meta_title'))->maxLength(255),
                Textarea::make('blog_meta_description')->label(__('blocks.settings.fields.blog_meta_description'))->rows(3)->maxLength(255),
                Toggle::make('blog_in_llms')->label(__('blocks.settings.fields.blog_in_llms')),
            ]);
    }
}
