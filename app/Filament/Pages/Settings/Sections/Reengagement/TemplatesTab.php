<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Письма» (ET-01): the switch of the editor of service mails.
 */
final class TemplatesTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('templates')
            ->label(__('reengagement.settings.tabs.templates'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('mail_templates'),
                Toggle::make('mail_templates_enabled')
                    ->label(__('reengagement.settings.fields.mail_templates_enabled'))
                    ->helperText(__('mail_templates.hints.editor')),
            ]);
    }
}
