<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Заказ вручную» (DO-01, DO-03, DO-07, DO-10, DO-11).
 */
final class ManualOrderTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('manual_order')
            ->label(__('order_desk.tabs.manual_order'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('manual_order'),
                Toggle::make('manual_order_enabled')->label(__('order_desk.fields.manual_order_enabled'))->helperText(__('order_desk.hints.manual_order_enabled')),
                TagsInput::make('manual_order_sources')
                    ->label(__('order_desk.fields.manual_order_sources'))
                    ->helperText(__('order_desk.hints.manual_order_sources'))
                    ->rules(['array', 'max:20'])
                    ->nestedRecursiveRules(['string', 'max:50']),
                Textarea::make('manual_consent_text')
                    ->label(__('order_desk.fields.manual_consent_text'))
                    ->helperText(__('order_desk.hints.manual_consent_text'))
                    ->rows(4)
                    ->maxLength(2000),
                Select::make('manual_order_status')
                    ->label(__('order_desk.fields.manual_order_status'))
                    ->helperText(__('order_desk.hints.manual_order_status'))
                    ->options([
                        OrderStatus::New->value => OrderStatus::New->label(OrderType::Order),
                        OrderStatus::Confirmed->value => OrderStatus::Confirmed->label(OrderType::Order),
                    ])
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('manual_notify_customer')->label(__('order_desk.fields.manual_notify_customer')),
                Toggle::make('manual_notify_shop')->label(__('order_desk.fields.manual_notify_shop')),
                // NF-85: existing pages are never overwritten, the sentence to paste is shown here.
                Textarea::make('policy_paragraph')
                    ->label(__('order_desk.fields.policy_paragraph'))
                    ->helperText(__('order_desk.hints.policy_paragraph'))
                    ->formatStateUsing(fn (): string => __('order_desk.manual.policy_paragraph'))
                    ->rows(4)
                    ->readOnly()
                    ->dehydrated(false),
            ]);
    }
}
