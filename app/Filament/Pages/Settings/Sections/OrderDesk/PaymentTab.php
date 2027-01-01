<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Filament\Support\FeatureStatus;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * «Оплата» (PS-01, PS-07, PS-08, PS-09).
 */
final class PaymentTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('payments')
            ->label(__('order_desk.tabs.payments'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('payments'),
                Toggle::make('payments_enabled')->label(__('order_desk.fields.payments_enabled'))->helperText(__('order_desk.hints.payments_enabled')),
                Toggle::make('payment_notify_paid')->label(__('order_desk.fields.payment_notify_paid')),
                Toggle::make('payment_notify_partial')->label(__('order_desk.fields.payment_notify_partial')),
                Toggle::make('payment_notify_refund')->label(__('order_desk.fields.payment_notify_refund')),
                Toggle::make('payment_show_to_customer')->label(__('order_desk.fields.payment_show_to_customer')),
                Toggle::make('payment_telegram_button')
                    ->label(__('order_desk.fields.payment_telegram_button'))
                    ->helperText(__('order_desk.hints.payment_telegram_button')),
            ]);
    }
}
