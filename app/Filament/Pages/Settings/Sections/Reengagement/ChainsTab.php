<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Reengagement;

use App\Enums\MailingPromoMode;
use App\Enums\MailTemplateKey;
use App\Enums\MarketingMessageKind;
use App\Enums\PromoType;
use App\Enums\TriggerChain;
use App\Filament\Support\FeatureStatus;
use App\Models\Category;
use App\Models\CustomerSegment;
use App\Models\PromoCode;
use App\Services\Marketing\Composers\ChainComposer;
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
 * «Цепочки» (TC-01…TC-10).
 */
final class ChainsTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('chains')
            ->label(__('reengagement.settings.tabs.chains'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('chains'),
                Toggle::make('chains_enabled')
                    ->label(__('reengagement.settings.fields.chains_enabled'))
                    // SB-01: not without the consent switch.
                    ->disabled(fn (Get $get): bool => ! $get('consent_enabled'))
                    ->helperText(fn (Get $get): string => __('reengagement.settings.hints.'.($get('consent_enabled') ? 'chains_enabled' : 'needs_consent'))),
                self::number('chains_per_day', 1, 5000),
                self::chain(TriggerChain::Welcome, [self::number('welcome_delay_hours', 0, 72)]),
                self::chain(TriggerChain::Winback, [
                    self::number('winback_days', 30, 365),
                    self::number('winback_max_days', 30, 3650)->gte('winback_days'),
                ]),
                self::chain(TriggerChain::Repeat, [
                    self::number('repeat_days', 7, 365),
                    Select::make('repeat_category_ids')
                        ->label(__('mail_templates.fields.repeat_category_ids'))
                        ->helperText(__('mail_templates.hints.repeat_category_ids'))
                        ->multiple()->searchable()->preload()
                        ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
                ]),
            ]);
    }

    /**
     * @param  list<mixed>  $own
     */
    private static function chain(TriggerChain $chain, array $own): Fieldset
    {
        $path = 'chain_options.'.$chain->value.'.';
        $key = MailTemplateKey::from('chain_'.$chain->value);
        $personal = fn (Get $get): bool => $get($path.'promo_mode') === MailingPromoMode::Personal->value;
        $shared = fn (Get $get): bool => $get($path.'promo_mode') === MailingPromoMode::Shared->value;

        return Fieldset::make($chain->label())->schema([
            Toggle::make('chain_'.$chain->value.'_enabled')->label(__('mail_templates.fields.chain_enabled'))->helperText(__('mail_templates.hints.chain_enabled'))->columnSpanFull(),
            Toggle::make($path.'email')->label(__('mail_templates.fields.channel_email')),
            Toggle::make($path.'telegram')->label(__('mail_templates.fields.channel_telegram')),
            ...$own,
            Select::make($path.'segment_id')
                ->label(__('mail_templates.fields.segment_id'))
                ->helperText(__('mail_templates.hints.segment_id'))
                ->options(fn (): array => CustomerSegment::query()->orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn (Get $get): bool => (bool) $get('segments_enabled')),
            Select::make($path.'promo_mode')
                ->label(__('mail_templates.fields.promo_mode'))
                ->helperText(__('mail_templates.hints.promo_mode'))
                ->options([
                    MailingPromoMode::None->value => __('mail_templates.promo_modes.none'),
                    MailingPromoMode::Shared->value => __('mail_templates.promo_modes.shared'),
                    MailingPromoMode::Personal->value => __('mail_templates.promo_modes.personal'),
                ])->required()->live(),
            Select::make($path.'promo_code_id')
                ->label(__('mail_templates.fields.promo_code_id'))
                ->helperText(__('mail_templates.hints.promo_code_id'))
                ->searchable()
                ->options(fn (): array => PromoCode::query()->whereNull('customer_id')->whereNull('batch_id')->orderBy('code')->limit(500)->pluck('code', 'id')->all())
                ->visible($shared)->required($shared)->live(),
            Text::make(__('mail_templates.hints.promo_unusable'))->color('warning')
                ->visible(function (Get $get) use ($path, $shared): bool {
                    $code = $shared($get) && filled($get($path.'promo_code_id')) ? PromoCode::query()->find((int) $get($path.'promo_code_id')) : null;

                    return $code !== null && ! ChainComposer::usable($code);
                }),
            Select::make($path.'promo_type')
                ->label(__('mail_templates.fields.promo_type'))
                ->helperText(__('mail_templates.hints.promo_type'))
                ->options([PromoType::Percent->value => PromoType::Percent->label(), PromoType::Fixed->value => PromoType::Fixed->label()])
                ->visible($personal)->required($personal)->live(),
            TextInput::make($path.'promo_value')
                ->label(__('mail_templates.fields.promo_value'))
                ->numeric()->visible($personal)->required($personal)->minValue(0.01)
                ->maxValue(fn (Get $get): int => $get($path.'promo_type') === PromoType::Percent->value ? 100 : 1000000),
            TextInput::make($path.'promo_days')->label(__('mail_templates.fields.promo_days'))
                ->integer()->visible($personal)->required($personal)->minValue(1)->maxValue(365),
            TextInput::make($path.'promo_min_total')->label(__('mail_templates.fields.promo_min_total'))
                ->numeric()->visible($personal)->required($personal)->minValue(0)->maxValue(99999999),
            Toggle::make($path.'promo_stackable')->label(__('mail_templates.fields.promo_stackable'))->visible($personal),
            SampleAction::make($key)->columnSpanFull(),
            Text::make(fn (): HtmlString => new HtmlString(nl2br(e(app(MarketingStats::class)->summary(MarketingMessageKind::from($key->value))))))
                ->visible(fn (): bool => app(MarketingFeatures::class)->isEnabled(MarketingMessageKind::from($key->value)))
                ->columnSpanFull(),
        ]);
    }

    private static function number(string $name, int $min, int $max): TextInput
    {
        return TextInput::make($name)
            ->label(__('mail_templates.fields.'.$name))
            ->integer()->required()->minValue($min)->maxValue($max);
    }
}
