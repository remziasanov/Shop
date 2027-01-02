<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Рассылки» (ML-13, ML-17, ML-18).
 */
final class MailingsTab
{
    public const MAX_HOSTS = 20;

    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('mailings')
            ->label(__('reengagement.settings.tabs.mailings'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('mailings'),
                Toggle::make('mailings_enabled')
                    ->label(__('reengagement.settings.fields.mailings_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => $get('consent_enabled') ? __('mailings.hints.mailings_enabled') : __('reengagement.settings.hints.needs_consent')),
                TextInput::make('mailing_min_interval_days')
                    ->label(__('mailings.settings.min_interval'))->helperText(__('mailings.hints.mailing_min_interval_days'))
                    ->integer()->required()->minValue(0)->maxValue(365),
                TagsInput::make('allowed_link_hosts')
                    ->label(__('mailings.settings.hosts'))->helperText(__('mailings.hints.allowed_link_hosts'))
                    ->nestedRecursiveRules(['string', 'max:253', 'regex:/^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$/'])
                    ->rule('max:'.self::MAX_HOSTS),
            ]);
    }
}
