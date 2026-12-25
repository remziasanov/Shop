<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Письма» — the feature of part 3; hidden (and its value not saved) until then.
 */
final class TemplatesTab
{
    public static function isLive(): bool
    {
        return false;
    }

    public static function make(): Tab
    {
        return Tab::make('templates')
            ->label(__('reengagement.settings.tabs.templates'))
            ->hidden(! self::isLive())
            ->schema([
                Toggle::make('mail_templates_enabled')
                    ->label(__('reengagement.settings.fields.mail_templates_enabled')),
            ]);
    }
}
