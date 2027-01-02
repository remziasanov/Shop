<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountRules\Schemas;

use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Enums\PromoScope;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Models\PromoCode;
use App\Services\Catalog\CategoryTree;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Discounts\TogetherFeature;
use App\Services\Search\SearchNormalizer;
use App\Support\Money;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * DS-23: the sections «Скидка», «На что действует», «Условия», «Кому и где», «Сочетание», «Показ». Fields of another
 * type are hidden; the server clears them (DiscountRuleSaver).
 */
final class DiscountRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        $isNth = fn (Get $get): bool => $get('type') === DiscountRuleType::NthItem->value;
        $isTogether = fn (Get $get): bool => $get('type') === DiscountRuleType::Together->value;

        return $schema->columns(1)->components([
            Section::make(__('discounts.admin.sections.discount'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')->label(__('discounts.admin.fields.name'))->required()->maxLength(150),
                    TextInput::make('public_name')->label(__('discounts.admin.fields.public_name'))->helperText(__('discounts.admin.hints.public_name'))->maxLength(80),
                    Toggle::make('is_active')->label(__('discounts.admin.fields.is_active'))->helperText(__('discounts.admin.hints.is_active'))->default(false),
                    Select::make('type')
                        ->label(__('discounts.admin.fields.type'))->helperText(__('discounts.admin.hints.type'))
                        // BT-01: «Купите вместе» is offered while it works, and on a rule that already is one.
                        ->options(fn (?DiscountRule $record): array => DiscountRuleType::options(app(TogetherFeature::class)->enabled() || $record?->type === DiscountRuleType::Together))
                        ->default(DiscountRuleType::Percent->value)
                        ->required()
                        ->native(false)
                        ->live()
                        // BT-02: the main products of a «together» rule are products or categories.
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            if ($state === DiscountRuleType::Together->value && ! in_array($get('scope'), [PromoScope::Products->value, PromoScope::Categories->value], true)) {
                                $set('scope', PromoScope::Products->value);
                            }
                        }),
                    TextInput::make('value')
                        ->label(fn (Get $get): string => __($isTogether($get) ? 'discounts.admin.fields.companion_percent' : 'discounts.admin.fields.value'))
                        ->suffix(fn (Get $get): string => $get('type') === DiscountRuleType::Fixed->value ? Money::CURRENCY_SIGN : '%')
                        ->helperText(fn (Get $get): string => match ($get('type')) {
                            DiscountRuleType::Fixed->value => __('discounts.admin.hints.value_fixed'),
                            DiscountRuleType::Together->value => __('discounts.admin.hints.value_together'),
                            default => __('discounts.admin.hints.value_percent'),
                        })
                        ->inputMode('decimal')
                        ->maxLength(20)
                        ->required(fn (Get $get): bool => ! $isNth($get))
                        ->visible(fn (Get $get): bool => ! $isNth($get)),
                    TextInput::make('buy_qty')->label(__('discounts.admin.fields.buy_qty'))->helperText(__('discounts.admin.hints.buy_qty'))->numeric()->integer()->minValue(1)->maxValue(99)->required($isNth)->visible($isNth),
                    TextInput::make('nth_percent')->label(__('discounts.admin.fields.nth_percent'))->helperText(__('discounts.admin.hints.nth_percent'))->numeric()->integer()->minValue(1)->maxValue(100)->suffix('%')->required($isNth)->visible($isNth),
                    TextInput::make('max_repeats')->label(fn (Get $get): string => __($isTogether($get) ? 'discounts.admin.fields.max_pairs' : 'discounts.admin.fields.max_repeats'))->helperText(fn (Get $get): string => $isTogether($get) ? __('discounts.admin.hints.max_repeats_together') : __('discounts.admin.hints.max_repeats'))
                        ->numeric()->integer()->minValue(1)->maxValue(9999)->visible(fn (Get $get): bool => $isNth($get) || $isTogether($get)),
                    TextInput::make('max_discount')->label(__('discounts.admin.fields.max_discount'))->helperText(__('discounts.admin.hints.max_discount'))->inputMode('decimal')->suffix(Money::CURRENCY_SIGN)->maxLength(20),
                ]),

            Section::make(__('discounts.admin.sections.scope'))
                ->schema([
                    Select::make('scope')
                        ->label(fn (Get $get): string => __($isTogether($get) ? 'discounts.admin.fields.main_products' : 'discounts.admin.fields.scope'))
                        ->options(fn (Get $get): array => $isTogether($get)
                            ? array_intersect_key(PromoScope::options(), [PromoScope::Products->value => true, PromoScope::Categories->value => true])
                            : PromoScope::options())
                        ->default(PromoScope::All->value)->required()->native(false)->live()->helperText(__('discounts.admin.hints.scope')),
                    Select::make('category_ids')
                        ->label(__('promo_admin.codes.fields.categories'))
                        ->helperText(__('discounts.admin.hints.category_ids'))
                        ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                        ->multiple()->searchable()->native(false)
                        ->visible(fn (Get $get): bool => $get('scope') === PromoScope::Categories->value),
                    Toggle::make('include_subcategories')
                        ->label(__('promo_admin.codes.fields.include_subcategories'))->helperText(__('discounts.admin.hints.include_subcategories'))
                        ->default(true)
                        ->visible(fn (Get $get): bool => $get('scope') === PromoScope::Categories->value),
                    self::products('product_ids', __('promo_admin.codes.fields.products'))
                        ->visible(fn (Get $get): bool => $get('scope') === PromoScope::Products->value),
                    self::products('companion_ids', __('discounts.admin.fields.companions'))
                        ->helperText(__('discounts.admin.hints.companions', ['max' => DiscountRuleSaver::MAX_COMPANIONS]))
                        ->maxItems(DiscountRuleSaver::MAX_COMPANIONS)
                        ->required($isTogether)
                        ->visible($isTogether),
                    TagsInput::make('brands')
                        ->label(__('promo_admin.codes.fields.brands'))->helperText(__('discounts.admin.hints.brands'))
                        ->suggestions(fn (): array => Product::query()->whereNotNull('brand')->where('brand', '!=', '')->distinct()->orderBy('brand')->limit(500)->pluck('brand')->all())
                        ->visible(fn (Get $get): bool => $get('scope') === PromoScope::Brands->value),
                ]),

            Section::make(__('discounts.admin.sections.conditions'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('min_subtotal')->label(__('discounts.admin.fields.min_subtotal'))->helperText(__('discounts.admin.hints.min_subtotal'))->inputMode('decimal')->suffix(Money::CURRENCY_SIGN)->maxLength(20),
                    TextInput::make('min_qty')->label(__('discounts.admin.fields.min_qty'))->helperText(__('discounts.admin.hints.min_qty'))->numeric()->integer()->minValue(1)->maxValue(9999)->visible(fn (Get $get): bool => ! $isNth($get) && ! $isTogether($get)),
                    DateTimePicker::make('starts_at')->label(__('discounts.admin.fields.starts_at'))->helperText(__('discounts.admin.hints.starts_at'))->seconds(false),
                    DateTimePicker::make('ends_at')->label(__('discounts.admin.fields.ends_at'))->helperText(__('discounts.admin.hints.ends_at'))->seconds(false),
                ]),

            Section::make(__('discounts.admin.sections.audience'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    CheckboxList::make('group_ids')
                        ->label(__('discounts.admin.fields.groups'))->helperText(__('discounts.admin.hints.group_ids'))
                        ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                        ->default(fn (): array => PromoCode::defaultGroupIds())
                        ->required()->minItems(1),
                    CheckboxList::make('channels')
                        ->label(__('discounts.admin.fields.channels'))
                        ->helperText(__('discounts.admin.hints.channels'))
                        ->options(collect(OrderChannel::cases())->mapWithKeys(fn (OrderChannel $c): array => [$c->value => $c->label()])->all()),
                ]),

            Section::make(__('discounts.admin.sections.combine'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('priority')->label(__('discounts.admin.fields.priority'))->helperText(__('discounts.admin.hints.priority'))->numeric()->integer()->minValue(0)->maxValue(9999)->default(100)->required(),
                    Toggle::make('stackable')->label(__('discounts.admin.fields.stackable'))->helperText(__('discounts.admin.hints.stackable'))->default(false),
                    Toggle::make('combines_with_promo')->label(__('discounts.admin.fields.combines_with_promo'))->helperText(__('discounts.admin.hints.combines_with_promo'))->default(false),
                    Toggle::make('applies_to_discounted')->label(__('discounts.admin.fields.applies_to_discounted'))->helperText(__('discounts.admin.hints.applies_to_discounted'))->default(false),
                ]),

            Section::make(__('discounts.admin.sections.display'))
                ->schema([
                    Toggle::make('show_hint')->label(__('discounts.admin.fields.show_hint'))->helperText(__('discounts.admin.hints.show_hint'))->default(true),
                ]),
        ]);
    }

    /** A multiple product search by name or article. */
    private static function products(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->multiple()->searchable()->native(false)
            ->getSearchResultsUsing(function (string $search): array {
                $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                return self::productOptions(Product::query()
                    ->where(fn ($q) => $q->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
                    ->orderBy('name')->limit(50)->get(['id', 'name', 'sku'])->all());
            })
            ->getOptionLabelsUsing(fn (array $values): array => self::productOptions(Product::withTrashed()->whereIn('id', $values)->get(['id', 'name', 'sku'])->all()));
    }

    /**
     * @param  list<Product>  $products
     * @return array<int, string>
     */
    private static function productOptions(array $products): array
    {
        $options = [];

        foreach ($products as $product) {
            $options[$product->id] = $product->name.' ('.$product->sku.')';
        }

        return $options;
    }
}
