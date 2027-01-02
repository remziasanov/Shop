<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Schemas;

use App\Enums\OrderChannel;
use App\Enums\SegmentConditionType;
use App\Filament\Resources\CustomerSegments\Support\PreviewsSegment;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Rules\RublesAmount;
use App\Services\Catalog\CategoryTree;
use App\Services\Search\SearchNormalizer;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentService;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * The condition builder of a segment (SG-03, SG-07): a type, then the fields of that type. «Посчитать» runs the preview of
 * the page ({@see PreviewsSegment}).
 */
final class SegmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label(__('segments.fields.name'))->required()->maxLength(SegmentService::NAME_LENGTH),
                Toggle::make('is_active')->label(__('segments.fields.is_active'))->helperText(__('segments.hints.is_active'))->default(true)->inline(false),
                Textarea::make('description')->label(__('segments.fields.description'))->maxLength(SegmentService::DESCRIPTION_LENGTH)->rows(2)->columnSpanFull(),
            ]),
            Section::make(__('segments.fields.conditions'))->description(__('segments.fields.conditions_hint'))->schema([
                Repeater::make('conditions')
                    ->hiddenLabel()
                    ->schema(self::conditionSchema())
                    ->columns(['default' => 1, 'md' => 3])
                    ->defaultItems(1)->minItems(1)->maxItems(SegmentConditions::MAX)
                    ->addActionLabel(__('segments.actions.add_condition'))
                    ->reorderable(false),
                Actions::make([
                    Action::make('countMembers')
                        ->label(__('segments.actions.count'))
                        ->color('gray')
                        ->action(fn ($livewire) => $livewire->countMembers()),
                ]),
                View::make('filament.segments.preview')->viewData(fn ($livewire): array => ['result' => $livewire->previewResult()]),
            ]),
        ]);
    }

    /**
     * @return list<Component>
     */
    private static function conditionSchema(): array
    {
        $for = fn (SegmentConditionType ...$types): \Closure => fn (Get $get): bool => in_array(SegmentConditionType::tryFrom((string) $get('type')), $types, true);
        $days = fn (string $name, string $label): TextInput => TextInput::make($name)->label($label)->numeric()->integer()->minValue(1)->maxValue(SegmentConditions::MAX_DAYS);
        $count = fn (string $name, string $label): TextInput => TextInput::make($name)->label($label)->numeric()->integer()->minValue(0)->maxValue(SegmentConditions::MAX_COUNT)
            ->visible($for(SegmentConditionType::OrdersCount));
        $amount = fn (string $name, string $label): TextInput => TextInput::make($name)->label($label)->inputMode('decimal')->suffix(Money::CURRENCY_SIGN)
            ->rule(new RublesAmount)->visible($for(SegmentConditionType::OrdersTotal));

        return [
            Select::make('type')->label(__('segments.fields.type'))->options(SegmentConditionType::options())->required()->native(false)->live(),
            Select::make('group_ids')->label(__('segments.fields.groups'))->multiple()->required()->native(false)
                ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                ->visible($for(SegmentConditionType::Group))->columnSpan(2),
            Select::make('registered_mode')->label(__('segments.fields.mode'))->helperText(__('segments.hints.registered_mode'))->required()->native(false)->live()
                ->options(['within' => __('segments.modes.registered_within'), 'before' => __('segments.modes.registered_before'), 'between' => __('segments.modes.registered_between')])
                ->visible($for(SegmentConditionType::Registered)),
            $days('registered_days', __('segments.fields.days'))->helperText(__('segments.hints.registered_days'))->required()
                ->visible(fn (Get $get): bool => $get('type') === SegmentConditionType::Registered->value && $get('registered_mode') !== 'between'),
            DatePicker::make('date_from')->label(__('segments.fields.date_from'))->helperText(__('segments.hints.date_from'))->required()
                ->visible(fn (Get $get): bool => $get('type') === SegmentConditionType::Registered->value && $get('registered_mode') === 'between'),
            DatePicker::make('date_to')->label(__('segments.fields.date_to'))->helperText(__('segments.hints.date_to'))->required()
                ->visible(fn (Get $get): bool => $get('type') === SegmentConditionType::Registered->value && $get('registered_mode') === 'between'),
            $count('count_from', __('segments.fields.from'))->helperText(__('segments.hints.count_from')),
            $count('count_to', __('segments.fields.to'))->helperText(__('segments.hints.count_to')),
            $amount('total_from', __('segments.fields.from'))->helperText(__('segments.hints.total_from')),
            $amount('total_to', __('segments.fields.to'))->helperText(__('segments.hints.total_to')),
            Select::make('last_mode')->label(__('segments.fields.mode'))->helperText(__('segments.hints.last_mode'))->required()->native(false)
                ->options(['within' => __('segments.modes.last_within'), 'before' => __('segments.modes.last_before')])
                ->visible($for(SegmentConditionType::LastOrder)),
            $days('last_days', __('segments.fields.days'))->helperText(__('segments.hints.last_days'))->required()->visible($for(SegmentConditionType::LastOrder)),
            Select::make('category_ids')->label(__('segments.fields.categories'))->helperText(__('segments.hints.category_ids'))->multiple()->searchable()->native(false)->required()
                ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                ->visible($for(SegmentConditionType::BoughtCategory)),
            Select::make('product_ids')->label(__('segments.fields.products'))->helperText(__('segments.hints.product_ids'))->multiple()->searchable()->native(false)->required()
                ->maxItems(SegmentConditions::MAX_PRODUCTS)
                ->getSearchResultsUsing(function (string $search): array {
                    $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                    return self::productLabels(Product::query()
                        ->where(fn ($query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
                        ->orderBy('name')->limit(50)->get(['id', 'name', 'sku'])->all());
                })
                ->getOptionLabelsUsing(fn (array $values): array => self::productLabels(Product::withTrashed()->whereIn('id', $values)->get(['id', 'name', 'sku'])->all()))
                ->visible($for(SegmentConditionType::BoughtProduct)),
            $days('period_days', __('segments.fields.period_days'))->helperText(__('segments.hints.period_days'))
                ->visible($for(SegmentConditionType::BoughtCategory, SegmentConditionType::BoughtProduct)),
            Select::make('channels')->label(__('segments.fields.channels'))->helperText(__('segments.hints.channels'))->multiple()->required()->native(false)
                ->options(array_combine(
                    array_map(fn (OrderChannel $channel): string => $channel->value, SegmentConditions::CHANNELS),
                    array_map(fn (OrderChannel $channel): string => $channel->label(), SegmentConditions::CHANNELS),
                ))
                ->visible($for(SegmentConditionType::Channel))->columnSpan(2),
            Select::make('telegram_value')->label(__('segments.fields.value'))->helperText(__('segments.hints.telegram_value'))->required()->native(false)
                ->options(['1' => __('segments.values.yes'), '0' => __('segments.values.no')])
                ->visible($for(SegmentConditionType::HasTelegram)),
            Select::make('consent_value')->label(__('segments.fields.value'))->helperText(__('segments.hints.consent_value'))->required()->native(false)
                ->options(array_combine(SegmentConditions::CONSENT_VALUES, array_map(fn (string $value): string => __('segments.values.consent_'.$value), SegmentConditions::CONSENT_VALUES)))
                ->visible($for(SegmentConditionType::Consent)),
        ];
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
