<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\BundleChoiceBase;
use App\Enums\FeedBuildTrigger;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Support\FeatureStatus;
use App\Services\Bundles\BundleAggregator;
use App\Services\Bundles\BundleFeatures;
use App\Services\Catalog\CatalogVersion;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Home\HomePageRenderer;
use App\Services\Seo\SitemapRebuild;
use App\Settings\CatalogSettings;
use App\Settings\DiscountSettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Settings → «Каталог и фильтры» (FL-05, FL-11, FL-14, FL-16, NF-68, BS-11). `attributes_migrated_at` (FL-04) is a flag of the
 * migration, not a field of the form: it is neither shown nor saved from here.
 */
class ManageCatalogSettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    /** BN-01: whether bundles were on before the save, to drop the caches when that changes. */
    private bool $bundlesWereOn = false;

    /** BN-56: the switch and the price base of the choice before the save. */
    private string $choiceWas = '';

    /** Marks written by services, never by the form. */
    private const SERVICE_FIELDS = ['attributes_migrated_at', 'bundles_used_at'];

    protected static string $settings = CatalogSettings::class;

    protected static string $translationKey = 'catalog';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static ?int $navigationSort = 90;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('catalog')->persistTabInQueryString()->tabs([
                Tab::make(__('shop.settings.catalog.tabs.general'))->schema([
                    Section::make(__('shop.settings.catalog.sections.filters'))->schema([
                        TextInput::make('filters_max_per_category')
                            ->label(__('shop.settings.catalog.fields.filters_max_per_category'))
                            ->helperText(__('shop.settings.catalog.hints.filters_max_per_category'))
                            ->numeric()->integer()->minValue(1)->maxValue(9)->required(),
                        TextInput::make('facets_cache_minutes')
                            ->label(__('shop.settings.catalog.fields.facets_cache_minutes'))
                            ->helperText(__('shop.settings.catalog.hints.facets_cache_minutes'))
                            ->numeric()->integer()->minValue(1)->maxValue(1440)->required(),
                    ])->columns(2),
                    Section::make(__('shop.settings.catalog.sections.seo'))->schema([
                        TextInput::make('seo_single_value_min_products')
                            ->label(__('shop.settings.catalog.fields.seo_single_value_min_products'))
                            ->helperText(__('shop.settings.catalog.hints.seo_single_value_min_products'))
                            ->numeric()->integer()->minValue(1)->maxValue(1000)->required(),
                    ]),
                    Section::make(__('shop.settings.catalog.sections.import'))->schema([
                        Toggle::make('create_attributes_on_import')
                            ->label(__('shop.settings.catalog.fields.create_attributes_on_import'))
                            ->helperText(__('shop.settings.catalog.hints.create_attributes_on_import')),
                        Toggle::make('create_options_on_import')
                            ->label(__('admin_variants.settings.create_options_on_import'))
                            ->helperText(__('admin_variants.hints.create_options_on_import')),
                    ]),
                    Section::make(__('admin_variants.settings.section'))->schema([
                        TextInput::make('max_variants_per_product')
                            ->label(__('admin_variants.settings.max_variants_per_product'))
                            ->helperText(__('admin_variants.hints.max_variants_per_product'))
                            ->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                    ]),
                    // NF-68: the version 3.1 features; all on by default. A switch is hidden until its feature exists (the stored
                    // value is kept: a hidden field is not saved); the part that builds the feature removes its `->hidden()`.
                    Section::make(__('shop.settings.catalog.sections.features'))->schema([
                        FeatureStatus::make(['wishlist', 'bought_together', 'auto_similar', 'recently_viewed', 'cart_related', 'search_layout_fix']),
                        Toggle::make('wishlist_enabled')->label(__('shop.settings.catalog.fields.wishlist_enabled'))->helperText(__('shop.settings.catalog.hints.wishlist_enabled')),
                        Toggle::make('bought_together_enabled')->label(__('shop.settings.catalog.fields.bought_together_enabled'))->helperText(__('shop.settings.catalog.hints.bought_together_enabled')),
                        Toggle::make('auto_similar_enabled')->label(__('shop.settings.catalog.fields.auto_similar_enabled'))->helperText(__('shop.settings.catalog.hints.auto_similar_enabled')),
                        Toggle::make('recently_viewed_enabled')->label(__('shop.settings.catalog.fields.recently_viewed_enabled'))->helperText(__('shop.settings.catalog.hints.recently_viewed_enabled')),
                        Toggle::make('cart_related_enabled')->label(__('shop.settings.catalog.fields.cart_related_enabled'))->helperText(__('shop.settings.catalog.hints.cart_related_enabled')),
                        // Stage 24, part D (search) unhides it.
                        Toggle::make('search_layout_fix_enabled')->label(__('shop.settings.catalog.fields.search_layout_fix_enabled'))->helperText(__('shop.settings.catalog.hints.search_layout_fix_enabled')),
                    ])->columns(2),
                    // BS-11: «Сообщить о поступлении».
                    Section::make(__('shop.settings.catalog.sections.back_in_stock'))->schema([
                        FeatureStatus::make('stock_subscriptions'),
                        Toggle::make('stock_subscriptions_enabled')
                            ->label(__('shop.settings.catalog.fields.stock_subscriptions_enabled'))
                            ->helperText(__('shop.settings.catalog.hints.stock_subscriptions_enabled'))
                            ->columnSpanFull(),
                        TextInput::make('stock_subscription_threshold')
                            ->label(__('shop.settings.catalog.fields.stock_subscription_threshold'))
                            ->numeric()->integer()->minValue(1)->maxValue(1000)->required(),
                        TextInput::make('stock_subscription_ttl_days')
                            ->label(__('shop.settings.catalog.fields.stock_subscription_ttl_days'))
                            ->numeric()->integer()->minValue(30)->maxValue(365)->required(),
                        TextInput::make('stock_subscription_run_limit')
                            ->label(__('shop.settings.catalog.fields.stock_subscription_run_limit'))
                            ->helperText(__('shop.settings.catalog.hints.stock_subscription_run_limit'))
                            ->numeric()->integer()->minValue(10)->maxValue(500)->required(),
                    ])->columns(3),
                ]),
                // BN-01, NF-138: everything here is off after an update.
                Tab::make(__('bundles.settings.tab'))->schema([
                    FeatureStatus::make('bundles'),
                    Toggle::make('bundles_enabled')
                        ->label(__('bundles.settings.enabled'))
                        ->helperText(__('bundles.settings.hints.bundles_enabled'))
                        ->disabled(! BundleFeatures::switchAvailable())
                        ->live(),
                    TextInput::make('bundle_max_items')
                        ->label(__('bundles.settings.max_items'))
                        ->numeric()->integer()->minValue(BundleFeatures::MIN_ITEMS_LIMIT)->maxValue(BundleFeatures::MAX_ITEMS_LIMIT)->required(),
                    Toggle::make('bundle_show_parts')->label(__('bundles.settings.show_parts')),
                    Toggle::make('bundle_show_on_parts')->label(__('bundles.settings.show_on_parts')),
                    Toggle::make('bundle_counts_as_discounted')
                        ->label(__('bundles.settings.counts_as_discounted'))
                        ->helperText(__('bundles.settings.hints.bundle_counts_as_discounted')),
                    // BN-30: bundles stay out of the feed unless asked for.
                    Toggle::make('bundle_feed_enabled')
                        ->label(__('bundles.settings.feed'))
                        ->helperText(__('bundles.settings.hints.bundle_feed_enabled')),
                    // BN-56, NF-159: off after an update; the switch is locked until part 2 of 3.6.1.
                    Section::make(__('bundles.choice.settings.section'))->schema([
                        FeatureStatus::make('bundle_choice'),
                        Toggle::make('bundle_choice_enabled')
                            ->label(__('bundles.choice.settings.enabled'))
                            ->helperText(__('bundles.choice.settings.hints.bundle_choice_enabled'))
                            ->disabled(fn (Get $get): bool => ! BundleFeatures::choiceSwitchAvailable() || ! $get('bundles_enabled')),
                        Select::make('bundle_choice_price_base')
                            ->label(__('bundles.choice.settings.price_base'))
                            ->helperText(__('bundles.choice.settings.hints.bundle_choice_price_base'))
                            ->options(BundleChoiceBase::options())
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->required()
                            ->disabled(fn (Get $get): bool => ! $get('bundles_enabled')),
                        Toggle::make('bundle_choice_preselect')
                            ->label(__('bundles.choice.settings.preselect'))
                            ->disabled(fn (Get $get): bool => ! $get('bundles_enabled')),
                        TextInput::make('bundle_choice_max_rows')
                            ->label(__('bundles.choice.settings.max_rows'))
                            ->numeric()->integer()->minValue(1)->maxValue(BundleFeatures::MAX_CHOICE_ROWS_LIMIT)->required()
                            ->disabled(fn (Get $get): bool => ! $get('bundles_enabled')),
                        TextInput::make('bundle_choice_max_variants')
                            ->label(__('bundles.choice.settings.max_variants'))
                            ->numeric()->integer()->minValue(2)
                            ->maxValue(fn (Get $get): int => max(2, min(BundleFeatures::MAX_CHOICE_VARIANTS_LIMIT, (int) ($get('max_variants_per_product') ?: BundleFeatures::MAX_CHOICE_VARIANTS_LIMIT))))
                            ->required()
                            ->disabled(fn (Get $get): bool => ! $get('bundles_enabled')),
                    ]),
                    // BT-01, BT-04: «Купите вместе» also needs the automatic discounts; their state is shown here.
                    Section::make(__('bundles.settings.together_section'))->schema([
                        FeatureStatus::make('together'),
                        Toggle::make('together_enabled')
                            ->label(__('bundles.settings.together'))
                            ->helperText(fn (): HtmlString => new HtmlString(
                                e(__(app(DiscountSettings::class)->enabled ? 'bundles.settings.hints.together_enabled_on' : 'bundles.settings.hints.together_enabled_off'))
                                .' <a class="underline" href="'.e(ManageDiscountSettings::getUrl()).'">'.e(__('bundles.settings.hints.together_enabled_link')).'</a>'
                            )),
                        TextInput::make('together_card_limit')
                            ->label(__('bundles.settings.together_limit'))
                            ->numeric()->integer()->minValue(1)->maxValue(6)->required(),
                    ]),
                ]),
            ]),
        ])->columns(1);
    }

    /**
     * The package writes the whole group from the object of this request. The fields that only services write
     * (CatalogState) are therefore read again, under a row lock held until the save commits.
     */
    public function save(): void
    {
        DB::transaction(fn () => parent::save());
    }

    protected function beforeSave(): void
    {
        // The two switches are locked with the service fields, in the order of the names: a sale re-reads them under a
        // shared lock in that same order (BundleFeatures::syncUnderLock()), so the upsert of the group never waits on a
        // reader that waits on it (BN-56).
        $stored = DB::table('settings')->where('group', CatalogSettings::group())
            ->whereIn('name', [...self::SERVICE_FIELDS, ...BundleFeatures::LOCKED_SWITCHES])
            ->orderBy('name')->lockForUpdate()->pluck('payload', 'name');
        $settings = app(CatalogSettings::class);

        foreach (self::SERVICE_FIELDS as $name) {
            $settings->{$name} = json_decode((string) $stored->get($name, 'null'), true);
        }

        $this->bundlesWereOn = $settings->bundles_enabled;
        $this->choiceWas = self::choiceState($settings);
    }

    private static function choiceState(CatalogSettings $settings): string
    {
        return ($settings->bundle_choice_enabled ? '1' : '0').$settings->bundle_choice_price_base;
    }

    /**
     * BN-01: switching bundles changes what the storefront, the sitemap and the feed hold.
     */
    protected function afterSave(): void
    {
        $settings = app(CatalogSettings::class);
        $choiceChanged = self::choiceState($settings) !== $this->choiceWas;

        if ($settings->bundles_enabled === $this->bundlesWereOn && ! $choiceChanged) {
            return;
        }

        DB::afterCommit(function () use ($choiceChanged): void {
            // BN-56: the cached figures and reasons of the bundles with choosable rows.
            if ($choiceChanged) {
                app(BundleAggregator::class)->refreshChoices();
            }

            HomePageRenderer::forget();
            CatalogVersion::bump();
            SitemapRebuild::request();
            app(YmlFeedBuilder::class)->request(FeedBuildTrigger::Settings);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['attributes_migrated_at'], $data['bundles_used_at']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['attributes_migrated_at'], $data['bundles_used_at']);

        if (! BundleFeatures::choiceSwitchAvailable()) {
            unset($data['bundle_choice_enabled']);
        }

        // A disabled field is not submitted; the server does not take it from anywhere else either.
        if (! BundleFeatures::switchAvailable()) {
            unset($data['bundles_enabled']);
        }

        return $data;
    }
}
