<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Enums\AgeRestriction;
use App\Enums\BundlePriceMode;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Models\Product;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundlePart;
use App\Services\Bundles\BundlePreview;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\UnitSearch;
use App\Support\Money;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * BN-47, BN-48: the «Состав комплекта» tab of the product form. The rows are saved by the pages through BundleEditor;
 * the state is never written to the model.
 */
final class BundleFields
{
    public const STATE = 'bundle_rows';

    /**
     * Whether the form is that of a bundle: the saved card, or «Создать комплект».
     */
    public static function isBundle(?Model $record, ?Component $livewire): bool
    {
        if ($record instanceof Product) {
            return $record->isBundle();
        }

        return $livewire instanceof CreateProduct && self::mayCreate($livewire->bundle);
    }

    /**
     * Whether a page opened as «Создать комплект» may make one; checked on every use, whatever the property says.
     */
    public static function mayCreate(bool $asked): bool
    {
        return $asked && app(BundleFeatures::class)->enabled() && Gate::allows('create', Product::class);
    }

    public static function mode(Get $get): BundlePriceMode
    {
        $value = $get('bundle_price_mode');

        return $value instanceof BundlePriceMode ? $value : (BundlePriceMode::tryFrom((string) $value) ?? BundlePriceMode::Percent);
    }

    public static function tab(): Tab
    {
        return Tab::make(__('bundles.admin.tab'))
            ->visible(fn (?Model $record, Component $livewire): bool => app(BundleFeatures::class)->enabled() && self::isBundle($record, $livewire))
            ->schema([
                Repeater::make(self::STATE)
                    ->label(__('bundles.admin.rows'))
                    ->schema([
                        Select::make('unit')
                            ->label(__('bundles.admin.unit'))
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => app(UnitSearch::class)->search($search, forBundle: true))
                            ->getOptionLabelUsing(fn (?string $value): ?string => $value === null ? null : app(UnitSearch::class)->title($value))
                            ->required()
                            ->live()
                            ->columnSpan(3),
                        TextInput::make('qty')
                            ->label(__('bundles.admin.qty'))
                            ->numeric()->integer()->minValue(1)->maxValue(BundleFeatures::MAX_PART_QTY)
                            ->default(1)
                            ->required()
                            ->live(onBlur: true),
                    ])
                    ->columns(['default' => 1, 'md' => 4])
                    ->maxItems(fn (): int => app(BundleFeatures::class)->maxItems())
                    ->minItems(1)
                    ->defaultItems(1)
                    ->reorderable()
                    ->addActionLabel(__('bundles.admin.add'))
                    ->live(),
                Select::make('bundle_price_mode')
                    ->label(__('bundles.admin.price_mode'))
                    ->options(BundlePriceMode::options())
                    ->default(BundlePriceMode::Percent->value)
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->required()
                    ->live(),
                TextInput::make('bundle_discount')
                    ->label(fn (Get $get): string => __(self::mode($get) === BundlePriceMode::Amount ? 'bundles.admin.discount_amount' : 'bundles.admin.discount_percent'))
                    ->inputMode('decimal')
                    ->maxLength(14)
                    ->default('0')
                    ->visible(fn (Get $get): bool => self::mode($get) !== BundlePriceMode::Fixed)
                    ->live(onBlur: true),
                Text::make(fn (Get $get): string => __(self::mode($get) === BundlePriceMode::Fixed ? 'bundles.admin.fixed_hint' : 'bundles.admin.calculated_hint')),
                Text::make(fn (Get $get): HtmlString => self::preview($get)),
            ]);
    }

    /**
     * BN-48. Every value is escaped: names come from the catalog.
     */
    private static function preview(Get $get): HtmlString
    {
        $age = $get('age_restriction');
        $result = app(BundlePreview::class)->run(
            (array) $get(self::STATE),
            self::mode($get),
            (string) $get('bundle_discount'),
            (string) $get('base_price'),
            filled($get('category_id')) ? (int) $get('category_id') : null,
            $age instanceof AgeRestriction ? $age : AgeRestriction::tryFrom((string) $age),
        );

        if ($result === null) {
            return new HtmlString('');
        }

        ['quote' => $quote, 'sum' => $sum, 'price' => $price, 'cost' => $cost, 'untracked' => $untracked] = $result;
        $lines = [];

        foreach ($quote->parts as $part) {
            $lines[] = self::partInfo($part);
        }

        $lines[] = $quote->qty === null ? __('bundles.admin.can_assemble_any') : __('bundles.admin.can_assemble', ['qty' => $quote->qty]);
        $limiting = $quote->limiting;

        if ($limiting !== null && ($unit = $limiting->unit()) !== null) {
            $lines[] = __('bundles.admin.limited_by', ['name' => $limiting->name(), 'available' => max($unit->stock_qty - $unit->reserved_qty, 0), 'need' => $limiting->qty]);
        }

        if ($sum !== null) {
            $lines[] = __('bundles.admin.separately', ['sum' => Money::format($sum)]);
        }

        if ($price !== null) {
            $lines[] = __('bundles.admin.price', ['sum' => Money::format($price)]);
        }

        if ($sum !== null && $price !== null && $sum > $price) {
            $lines[] = __('bundles.admin.benefit', ['sum' => Money::format($sum - $price), 'percent' => (int) round(($sum - $price) * 100 / $sum)]);
        }

        if ($cost !== null && $price !== null && app(PermissionService::class)->allowsCurrent('reports.margin')) {
            $lines[] = __('bundles.admin.cost', [
                'cost' => Money::format($cost),
                'margin' => Money::format($price - $cost),
                'percent' => $price > 0 ? number_format(($price - $cost) * 100 / $price, 1, ',', '') : '0',
            ]);

            if ($price < $cost) {
                $lines[] = __('bundles.admin.warn_below_cost');
            }
        }

        if ($sum !== null && $price !== null && $price > $sum) {
            $lines[] = __('bundles.admin.warn_above_sum');
        }

        if ($untracked) {
            $lines[] = __('bundles.admin.warn_untracked');
        }

        if ($quote->issue !== null) {
            $lines[] = __('bundles.admin.warn_issue', ['issue' => $quote->issue->label()]);
        }

        return new HtmlString(implode('<br>', array_map(fn (string $line): string => e($line), $lines)));
    }

    private static function partInfo(BundlePart $part): string
    {
        $unit = $part->unit();
        $stock = $unit?->stock_qty === null ? __('bundles.admin.row_untracked') : (string) max($unit->stock_qty - $unit->reserved_qty, 0);
        $info = __('bundles.admin.row_info', ['sku' => $unit->sku ?? '?', 'price' => $unit === null ? '—' : Money::format(Money::fromRubles((string) $unit->final_price)), 'stock' => $stock]);
        $active = $part->product !== null && $part->product->is_active && ($part->variant === null || $part->variant->is_active);

        return __('bundles.part_line', ['name' => $part->name(), 'qty' => $part->qty]).': '.$info.($active ? '' : ', '.__('bundles.admin.row_inactive'));
    }
}
