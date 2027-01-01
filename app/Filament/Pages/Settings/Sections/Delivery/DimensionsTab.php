<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Delivery;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\FeatureStatus;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DimensionSummary;
use App\Services\Delivery\Measure;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Illuminate\Support\HtmlString;

/**
 * «Вес и габариты» (WD-01, WD-03, WD-04, WD-08).
 */
final class DimensionsTab
{
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        $grams = fn (string $name, int $min, int $max): TextInput => TextInput::make($name)
            ->label(__('delivery_settings.fields.'.$name))
            ->numeric()->integer()->minValue($min)->maxValue($max)
            ->required();

        $side = fn (string $name): TextInput => TextInput::make($name)
            ->label(__('delivery_settings.fields.'.$name))
            ->inputMode('decimal')->rules(['regex:/^\d{1,3}([.,]\d)?$/'])
            ->required()
            ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? Measure::cmFromMm((int) $state) : null)
            ->dehydrateStateUsing(fn (mixed $state): int => Measure::mmFromCm((string) $state));

        return Tab::make('dimensions')
            ->label(__('delivery_settings.tabs.dimensions'))
            ->hidden(! self::isLive())
            ->columns(['default' => 1, 'md' => 3])
            ->schema([
                FeatureStatus::make('dimensions'),
                Toggle::make('dimensions_enabled')
                    ->label(__('delivery_settings.fields.dimensions_enabled'))
                    ->helperText(__('delivery_settings.hints.dimensions_enabled'))
                    ->columnSpanFull(),
                $grams('default_weight_g', 1, Measure::MAX_WEIGHT_G),
                $grams('package_weight_g', 0, 5000),
                $side('default_length_mm')->columnStart(1),
                $side('default_width_mm'),
                $side('default_height_mm'),
                Text::make(fn (): HtmlString => self::summary())
                    ->visible(fn (): bool => app(DeliveryFeatures::class)->dimensions())
                    ->columnSpanFull(),
            ]);
    }

    private static function summary(): HtmlString
    {
        $counts = app(DimensionSummary::class)->counts();
        $url = ProductResource::getUrl('index', ['filters' => ['weight' => ['value' => DimensionSummary::NONE]]]);

        return new HtmlString(e(__('delivery_settings.summary', $counts))
            .' <a class="underline" href="'.e($url).'">'.e(__('delivery_settings.summary_link')).'</a>');
    }
}
