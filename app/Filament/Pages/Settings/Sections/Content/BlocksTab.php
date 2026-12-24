<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Content;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Блоки» (PB-14). Live since the page blocks of stage 28.
 */
final class BlocksTab
{
    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('blocks')
            ->label(__('blocks.settings.tabs.blocks'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('faq_json_ld')
                    ->label(__('blocks.settings.fields.faq_json_ld'))
                    ->helperText(__('blocks.settings.hints.faq_json_ld')),
            ]);
    }
}
