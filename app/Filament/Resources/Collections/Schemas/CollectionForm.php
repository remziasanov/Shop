<?php

declare(strict_types=1);

namespace App\Filament\Resources\Collections\Schemas;

use App\Enums\AttributeType;
use App\Enums\BlockPlace;
use App\Enums\CatalogSort;
use App\Enums\CollectionMode;
use App\Filament\Resources\Products\Support\PhotoUpload;
use App\Filament\Support\HomeBlocksSchema;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\Product;
use App\Models\User;
use App\Services\Access\CatalogAccess;
use App\Services\Catalog\CategoryTree;
use App\Services\Collections\CollectionFilter;
use App\Services\Collections\CollectionRules;
use App\Services\Collections\CollectionSaver;
use App\Services\Home\HomeHtmlBlocks;
use App\Services\Media\CategoryImageImporter;
use App\Services\Search\SearchNormalizer;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tabs «Основное», «Товары» / «Правила», «Блоки», «SEO» (CL-24). The `rule_*`, `product_ids` and image fields are not
 * columns: {@see CollectionSaver} turns them into the stored values.
 */
final class CollectionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('collection')->columnSpanFull()->tabs([
                self::mainTab(),
                self::productsTab(),
                self::rulesTab(),
                Tab::make(__('collections.admin.tabs.blocks'))->schema([
                    Section::make(__('blocks.admin.blocks_top'))->schema([HomeBlocksSchema::builder(self::canEditHtml(), BlockPlace::CollectionTop, 'blocks_top')]),
                    Section::make(__('blocks.admin.blocks_bottom'))->schema([HomeBlocksSchema::builder(self::canEditHtml(), BlockPlace::CollectionBottom, 'blocks_bottom')]),
                ]),
                Tab::make(__('collections.admin.tabs.seo'))->schema([
                    TextInput::make('meta_title')->label(__('collections.admin.fields.meta_title'))->maxLength(255),
                    Textarea::make('meta_description')->label(__('collections.admin.fields.meta_description'))->rows(3)->maxLength(255),
                    Toggle::make('noindex')->label(__('collections.admin.fields.noindex'))->helperText(__('collections.admin.hints.noindex')),
                ]),
            ]),
        ]);
    }

    private static function mainTab(): Tab
    {
        return Tab::make(__('collections.admin.tabs.main'))->schema([
            TextEntry::make('warnings')
                ->label(__('collections.admin.warnings_title'))
                ->state(fn (mixed $livewire): array => property_exists($livewire, 'warnings') ? $livewire->warnings : [])
                ->listWithLineBreaks()
                ->color('warning')
                ->visible(fn (mixed $livewire): bool => property_exists($livewire, 'warnings') && $livewire->warnings !== []),
            Section::make()->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label(__('collections.admin.fields.name'))->required()->maxLength(150),
                TextInput::make('slug')->label(__('collections.admin.fields.slug'))->helperText(__('collections.admin.hints.slug'))->maxLength(240),
                Select::make('mode')
                    ->label(__('collections.admin.fields.mode'))
                    ->options(CollectionMode::options())
                    ->default(CollectionMode::Manual->value)
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, mixed $set): void {
                        $set('default_sort', $state === CollectionMode::Manual->value || $state === CollectionMode::Manual ? CollectionFilter::MANUAL_SORT : CatalogSort::Default->value);
                    }),
                Select::make('default_sort')
                    ->label(__('collections.admin.fields.default_sort'))
                    ->options(fn (Get $get): array => self::sorts($get('mode')))
                    ->default(CollectionFilter::MANUAL_SORT)
                    ->required()
                    ->native(false),
                Toggle::make('is_active')->label(__('collections.admin.fields.is_active')),
                Toggle::make('in_index')->label(__('collections.admin.fields.in_index'))->default(true),
                DateTimePicker::make('starts_at')->label(__('collections.admin.fields.starts_at'))->seconds(false),
                DateTimePicker::make('ends_at')->label(__('collections.admin.fields.ends_at'))->seconds(false)
                    ->after('starts_at')
                    ->helperText(__('collections.admin.hints.period')),
                Select::make('filter_category_id')
                    ->label(__('collections.admin.fields.filter_category'))
                    ->helperText(__('collections.admin.hints.filter_category'))
                    ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                    ->searchable()
                    ->native(false),
                Select::make('visible_group_ids')
                    ->label(__('collections.admin.fields.visible_group_ids'))
                    ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                    ->multiple()
                    ->searchable()
                    ->native(false),
                Textarea::make('summary')->label(__('collections.admin.fields.summary'))->maxLength(300)->rows(2)->columnSpanFull(),
                RichEditor::make('description')->label(__('collections.admin.fields.description'))->columnSpanFull()->fileAttachments(false),
                ImageEntry::make('image_path')
                    ->label(__('collections.admin.fields.image_current'))
                    ->disk('public')
                    ->visible(fn (?Collection $record): bool => filled($record?->image_path)),
                Toggle::make('remove_image')
                    ->label(__('collections.admin.fields.image_remove'))
                    ->visible(fn (?Collection $record): bool => filled($record?->image_path)),
                FileUpload::make('new_image')
                    ->label(__('collections.admin.fields.image'))
                    ->helperText(__('collections.admin.hints.image'))
                    ->image()
                    ->disk(CategoryImageImporter::TEMP_DISK)
                    ->directory(CategoryImageImporter::TEMP_DIRECTORY)
                    ->visibility('private')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                    ->maxSize(intdiv(PhotoUpload::effectiveMaxBytes(), 1024))
                    ->columnSpanFull(),
            ]),
        ]);
    }

    private static function productsTab(): Tab
    {
        return Tab::make(__('collections.admin.tabs.products'))
            ->visible(fn (Get $get): bool => self::isManual($get('mode')))
            ->schema([
                Select::make('product_ids')
                    ->label(__('collections.admin.fields.products'))
                    ->helperText(__('collections.admin.hints.products'))
                    ->multiple()
                    ->reorderable()
                    ->maxItems(CollectionSaver::MAX_PRODUCTS)
                    ->searchable()
                    ->native(false)
                    ->getSearchResultsUsing(function (string $search): array {
                        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                        return self::productOptions(fn (Builder $query) => $query
                            ->where(fn (Builder $q) => $q->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("sku like ? escape '!'", [$like]))
                            ->orderBy('name')->limit(50));
                    })
                    ->getOptionLabelsUsing(fn (array $values): array => self::productOptions(fn (Builder $query) => $query->whereIn('id', $values))),
            ]);
    }

    private static function rulesTab(): Tab
    {
        return Tab::make(__('collections.admin.tabs.rules'))
            ->visible(fn (Get $get): bool => ! self::isManual($get('mode')))
            ->schema([
                TextEntry::make('rules_hint')->hiddenLabel()->state(__('collections.admin.hints.rules')),
                Select::make('rule_categories')
                    ->label(__('collections.admin.fields.categories'))
                    ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                    ->multiple()
                    ->maxItems(20)
                    ->searchable()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, mixed $set): void {
                        // CL-12: the form offers the single category of the rules as the filter set.
                        if (count((array) $state) === 1 && blank($get('filter_category_id'))) {
                            $set('filter_category_id', (int) array_values((array) $state)[0]);
                        }
                    }),
                Select::make('rule_brands')
                    ->label(__('collections.admin.fields.brands'))
                    ->multiple()
                    ->maxItems(50)
                    ->searchable()
                    ->native(false)
                    ->getSearchResultsUsing(function (string $search): array {
                        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                        return self::brandOptions(fn (Builder $query) => $query->whereRaw("brand like ? escape '!'", [$like])->limit(50));
                    })
                    ->getOptionLabelsUsing(fn (array $values): array => self::brandOptions(fn (Builder $query) => $query->whereIn('brand', $values))),
                Repeater::make('rule_attributes')
                    ->label(__('collections.admin.fields.attributes'))
                    ->addActionLabel(__('collections.admin.fields.attribute_add'))
                    ->maxItems(3)
                    ->defaultItems(0)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('attribute_id')
                            ->label(__('collections.admin.fields.attribute'))
                            ->options(fn (): array => Attribute::query()->where('type', AttributeType::List->value)->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (mixed $set) => $set('value_ids', [])),
                        Select::make('value_ids')
                            ->label(__('collections.admin.fields.values'))
                            ->multiple()
                            ->maxItems(20)
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->options(fn (Get $get): array => AttributeValue::query()->where('attribute_id', (int) $get('attribute_id'))->orderBy('sort_order')->orderBy('id')->pluck('value', 'id')->all()),
                    ]),
                Section::make()->columns(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('rule_price_from')->label(__('collections.admin.fields.price_from'))->inputMode('decimal')->regex('/^\s*\d{1,9}([.,]\d{1,2})?\s*$/'),
                    TextInput::make('rule_price_to')->label(__('collections.admin.fields.price_to'))->inputMode('decimal')->regex('/^\s*\d{1,9}([.,]\d{1,2})?\s*$/')
                        ->rules([fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                            $rules = CollectionRules::fromForm(['rule_price_from' => $get('rule_price_from'), 'rule_price_to' => $value]);

                            if ($rules->priceFrom !== null && $rules->priceTo !== null && $rules->priceTo < $rules->priceFrom) {
                                $fail(__('collections.errors.price_range'));
                            }
                        }]),
                    CheckboxList::make('rule_flags')->label(__('collections.admin.fields.flags'))->options([
                        'hit' => __('storefront.labels.hit'),
                        'new' => __('storefront.labels.new'),
                    ]),
                    TextInput::make('rule_new_days')->label(__('collections.admin.fields.new_days'))->numeric()->integer()->minValue(1)->maxValue(365),
                    Toggle::make('rule_discounted')->label(__('collections.admin.fields.discounted'))->helperText(__('collections.admin.fields.discounted_hint')),
                    Toggle::make('rule_in_stock')->label(__('collections.admin.fields.in_stock')),
                    Select::make('preview_group_id')
                        ->label(__('collections.admin.preview_group'))
                        ->options(fn (): array => CustomerGroup::query()->ordered()->pluck('name', 'id')->all())
                        ->default(fn (): int => app(CatalogAccess::class)->guestGroup()->id)
                        ->native(false)
                        ->dehydrated(false),
                ]),
                Actions::make([
                    Action::make('check_rules')
                        ->label(__('collections.admin.check_rules'))
                        ->color('gray')
                        ->action(function (mixed $livewire): void {
                            $livewire->checkRules();
                        }),
                ]),
                TextEntry::make('rules_preview')
                    ->hiddenLabel()
                    ->state(fn (mixed $livewire): array => property_exists($livewire, 'rulesPreview') ? $livewire->rulesPreview : [])
                    ->listWithLineBreaks()
                    ->visible(fn (mixed $livewire): bool => property_exists($livewire, 'rulesPreview') && $livewire->rulesPreview !== []),
            ]);
    }

    /** @return array<string, string> */
    private static function sorts(mixed $mode): array
    {
        $options = CatalogSort::options();

        return self::isManual($mode) ? [CollectionFilter::MANUAL_SORT => __('collections.admin.sorts.manual')] + $options : $options;
    }

    private static function isManual(mixed $mode): bool
    {
        return $mode === null || $mode === CollectionMode::Manual || $mode === CollectionMode::Manual->value;
    }

    /**
     * @param  \Closure(Builder<Product>): mixed  $constrain
     * @return array<string, string> existing brands, name => name
     */
    private static function brandOptions(\Closure $constrain): array
    {
        $query = Product::query()->whereNotNull('brand')->where('brand', '!=', '')->distinct()->orderBy('brand');
        $constrain($query);

        return $query->pluck('brand', 'brand')->all();
    }

    /**
     * @param  \Closure(Builder<Product>): mixed  $constrain
     * @return array<int, string>
     */
    private static function productOptions(\Closure $constrain): array
    {
        $query = Product::query();
        $constrain($query);
        $options = [];

        foreach ($query->get(['id', 'name', 'sku', 'is_active']) as $product) {
            $label = $product->name.' ('.$product->sku.')';
            $options[$product->id] = $product->is_active ? $label : __('collections.admin.product_off', ['label' => $label]);
        }

        return $options;
    }

    private static function canEditHtml(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(HomeHtmlBlocks::class)->canEdit($user);
    }
}
