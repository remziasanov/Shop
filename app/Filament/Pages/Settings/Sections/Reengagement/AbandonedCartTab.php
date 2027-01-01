<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Enums\MailTemplateKey;
use App\Enums\MarketingMessageKind;
use App\Enums\PromoType;
use App\Filament\Support\FeatureStatus;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Marketing\MarketingStats;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

/**
 * «Брошенная корзина» (AC-01, AC-07, AC-10, AC-12).
 */
final class AbandonedCartTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('abandoned_cart')
            ->label(__('reengagement.settings.tabs.abandoned_cart'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('abandoned_cart'),
                Toggle::make('abandoned_cart_enabled')
                    ->label(__('reengagement.settings.fields.abandoned_cart_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => __('reengagement.settings.hints.'.($get('consent_enabled') ? 'abandoned_cart_enabled' : 'needs_consent'))),
                Toggle::make('abandoned_cart_email')->label(__('mail_templates.fields.channel_email')),
                Toggle::make('abandoned_cart_telegram')->label(__('mail_templates.fields.channel_telegram')),
                self::number('abandoned_cart_delay_hours', 1, 72),
                self::money('abandoned_cart_min_total'),
                self::number('abandoned_cart_interval_days', 1, 90),
                Toggle::make('abandoned_cart_single_channel')->label(__('mail_templates.fields.abandoned_cart_single_channel')),
                Fieldset::make(__('mail_templates.fields.promo'))->schema([
                    Toggle::make('abandoned_cart_promo_enabled')->label(__('mail_templates.fields.abandoned_cart_promo_enabled'))->helperText(__('mail_templates.hints.abandoned_cart_promo_enabled'))->live()->columnSpanFull(),
                    Select::make('abandoned_cart_promo_type')
                        ->label(__('mail_templates.fields.promo_type'))
                        ->helperText(__('mail_templates.hints.promo_type'))
                        ->options([PromoType::Percent->value => PromoType::Percent->label(), PromoType::Fixed->value => PromoType::Fixed->label()])
                        ->required()->live(),
                    TextInput::make('abandoned_cart_promo_value')
                        ->label(__('mail_templates.fields.promo_value'))
                        ->numeric()->required()->minValue(0.01)
                        ->maxValue(fn (Get $get): int => $get('abandoned_cart_promo_type') === PromoType::Percent->value ? 100 : 1000000),
                    self::number('abandoned_cart_promo_days', 1, 365),
                    self::money('abandoned_cart_promo_min_total'),
                    self::number('abandoned_cart_promo_interval_days', 7, 365),
                    Toggle::make('abandoned_cart_promo_stackable')->label(__('mail_templates.fields.promo_stackable')),
                ]),
                SampleAction::make(MailTemplateKey::AbandonedCart),
                // Counted only for a feature that is on: the page costs nothing otherwise.
                Text::make(fn (): HtmlString => new HtmlString(nl2br(e(app(MarketingStats::class)->summary(MarketingMessageKind::AbandonedCart)))))
                    ->visible(fn (): bool => app(MarketingFeatures::class)->isEnabled(MarketingMessageKind::AbandonedCart)),
            ]);
    }

    private static function number(string $name, int $min, int $max): TextInput
    {
        return TextInput::make($name)
            ->label(__('mail_templates.fields.'.$name))
            ->integer()->required()->minValue($min)->maxValue($max);
    }

    private static function money(string $name): TextInput
    {
        return TextInput::make($name)
            ->label(__('mail_templates.fields.'.$name))
            ->numeric()->required()->minValue(0)->maxValue(99999999);
    }
}
