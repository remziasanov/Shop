<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Schemas;

use App\Enums\MailingAudience;
use App\Enums\MailingPromoMode;
use App\Enums\MarketingChannel;
use App\Enums\PromoType;
use App\Models\CustomerSegment;
use App\Models\Product;
use App\Models\PromoCode;
use App\Services\Marketing\Mailings\MailingSaver;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Search\SearchNormalizer;
use App\Settings\ReengagementSettings;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * The draft of a mailing (ML-14, ML-15, ML-19). The rules are those of {@see MailingSaver}.
 */
final class MailingForm
{
    public static function configure(Schema $schema): Schema
    {
        $segments = fn (): bool => app(MarketingFeatures::class)->segments();
        $telegram = fn (Get $get): bool => in_array(MarketingChannel::Telegram->value, (array) $get('channels'), true);
        $mode = fn (MailingPromoMode $mode): \Closure => fn (Get $get): bool => $get('promo_mode') === $mode->value;

        return $schema->columns(1)->components([
            Section::make(__('mailings.sections.main'))->columns(['default' => 1, 'md' => 2])->schema([
                Hidden::make('version'),
                TextInput::make('name')->label(__('mailings.fields.name'))->required()->maxLength(MailingSaver::NAME_LENGTH),
                TextInput::make('code')->label(__('mailings.fields.code'))->helperText(__('mailings.hints.code'))->required()->maxLength(40),
                CheckboxList::make('channels')->label(__('mailings.fields.channels'))->options(MarketingChannel::options())->required()->live()->default([MarketingChannel::Email->value]),
                Radio::make('audience')->label(__('mailings.fields.audience'))->required()->live()->default(MailingAudience::All->value)
                    ->options(fn (): array => $segments()
                        ? [MailingAudience::All->value => __('mailings.audience.all'), MailingAudience::Segment->value => __('mailings.audience.segment')]
                        : [MailingAudience::All->value => __('mailings.audience.all')]),
                Select::make('segment_id')->label(__('mailings.fields.segment'))->native(false)->searchable()
                    ->options(fn (): array => CustomerSegment::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => $get('audience') === MailingAudience::Segment->value),
            ]),
            Section::make(__('mailings.sections.content'))->description(__('mailings.hints.variables'))->schema([
                TextInput::make('subject')->label(__('mailings.fields.subject'))->maxLength(MailingSaver::SUBJECT_LENGTH),
                TextInput::make('preheader')->label(__('mailings.fields.preheader'))->maxLength(MailingSaver::SUBJECT_LENGTH),
                Textarea::make('body')->label(__('mailings.fields.body'))->helperText(__('mailings.hints.body'))->rows(14)->maxLength(MailingSaver::BODY_LENGTH),
                Textarea::make('telegram_body')->label(__('mailings.fields.telegram_body'))->helperText(__('mailings.hints.telegram_body'))
                    ->rows(5)->maxLength(MailingSaver::TELEGRAM_LENGTH)->visible($telegram),
                TextInput::make('button_text')->label(__('mailings.fields.button_text'))->maxLength(MailingSaver::BUTTON_LENGTH),
                TextInput::make('button_url')->label(__('mailings.fields.button_url'))->helperText(__('mailings.hints.button_url'))->maxLength(500),
                Select::make('product_ids')->label(__('mailings.fields.products'))->multiple()->searchable()->native(false)
                    ->maxItems(MailingSaver::MAX_PRODUCTS)
                    ->getSearchResultsUsing(function (string $search): array {
                        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                        return self::productLabels(Product::query()->where('is_active', true)
                            ->where(fn ($query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
                            ->orderBy('name')->limit(50)->get(['id', 'name', 'sku'])->all());
                    })
                    ->getOptionLabelsUsing(fn (array $values): array => self::productLabels(Product::withTrashed()->whereIn('id', $values)->get(['id', 'name', 'sku'])->all())),
            ]),
            Section::make(__('mailings.sections.promo'))->columns(['default' => 1, 'md' => 2])->schema([
                Radio::make('promo_mode')->label(__('mailings.fields.promo_mode'))->required()->live()->default(MailingPromoMode::None->value)->columnSpanFull()
                    ->options(array_combine(
                        array_map(fn (MailingPromoMode $case): string => $case->value, MailingPromoMode::cases()),
                        array_map(fn (MailingPromoMode $case): string => __('mailings.promo_modes.'.$case->value), MailingPromoMode::cases()),
                    )),
                Select::make('promo_code_id')->label(__('mailings.fields.promo_code'))->native(false)->searchable()->visible($mode(MailingPromoMode::Shared))
                    ->options(fn (): array => PromoCode::query()->whereNull('customer_id')->where('is_active', true)
                        ->orderByDesc('id')->limit(200)->pluck('code', 'id')->all()),
                Select::make('promo_params.type')->label(__('mailings.fields.promo_type'))->native(false)->default(PromoType::Percent->value)->live()
                    ->options(PromoType::options())->visible($mode(MailingPromoMode::Personal)),
                TextInput::make('promo_params.value')->label(__('mailings.fields.promo_value'))->inputMode('decimal')
                    ->visible(fn (Get $get): bool => $get('promo_mode') === MailingPromoMode::Personal->value && $get('promo_params.type') !== PromoType::FreeDelivery->value),
                TextInput::make('promo_params.days')->label(__('mailings.fields.promo_days'))->numeric()->integer()->default(14)->minValue(1)->maxValue(365)
                    ->visible($mode(MailingPromoMode::Personal)),
                TextInput::make('promo_params.min_total')->label(__('mailings.fields.promo_min_total'))->inputMode('decimal')->visible($mode(MailingPromoMode::Personal)),
                Toggle::make('promo_params.stackable')->label(__('mailings.fields.promo_stackable'))->visible($mode(MailingPromoMode::Personal)),
            ]),
            Section::make(__('mailings.sections.sending'))->columns(['default' => 1, 'md' => 3])->schema([
                TextInput::make('exclude_recent_days')->label(__('mailings.fields.exclude_recent_days'))->helperText(__('mailings.hints.exclude_recent_days'))
                    ->numeric()->integer()->minValue(0)->maxValue(365)->default(fn (): int => app(ReengagementSettings::class)->mailing_min_interval_days),
                DateTimePicker::make('scheduled_at')->label(__('mailings.fields.scheduled_at'))->helperText(__('mailings.hints.scheduled_at'))->seconds(false),
                TextInput::make('send_days')->label(__('mailings.fields.send_days'))->numeric()->integer()->minValue(1)->maxValue(30)->default(7),
            ]),
        ]);
    }

    /**
     * @param  list<Product>  $products
     * @return array<int, string>
     */
    private static function productLabels(array $products): array
    {
        $labels = [];

        foreach ($products as $product) {
            $labels[$product->id] = $product->name.' ('.$product->sku.')';
        }

        return $labels;
    }
}
