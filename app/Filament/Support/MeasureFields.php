<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Measure;
use Closure;
use Filament\Forms\Components\TextInput;
use InvalidArgumentException;

/**
 * The inputs of weight (kg) and dimensions (cm) over columns in grams and millimetres (WD-02). Hidden while the feature
 * is off, so a save keeps the stored values.
 */
final class MeasureFields
{
    public static function visible(): bool
    {
        return app(DeliveryFeatures::class)->dimensions();
    }

    public static function weight(string $name): TextInput
    {
        return TextInput::make($name)
            ->label(__('delivery.fields.weight'))
            ->helperText(__('delivery.hints.weight_unit'))
            ->inputMode('decimal')
            ->maxLength(12)
            ->rules([self::rule(Measure::gramsFromKg(...), __('delivery.errors.weight_value'))])
            ->formatStateUsing(fn (mixed $state): ?string => is_int($state) ? Measure::kgFromGrams($state) : null)
            ->dehydrateStateUsing(fn (mixed $state): ?int => filled($state) ? Measure::gramsFromKg((string) $state) : null)
            ->visible(fn (): bool => self::visible());
    }

    /**
     * Length, width and height: all three or none.
     *
     * @return list<TextInput>
     */
    public static function dimensions(string $prefix = ''): array
    {
        $names = [$prefix.'length_mm', $prefix.'width_mm', $prefix.'height_mm'];
        $labels = ['delivery.fields.length', 'delivery.fields.width', 'delivery.fields.height'];

        return array_map(function (string $name, string $label) use ($names): TextInput {
            $others = array_values(array_diff($names, [$name]));

            return TextInput::make($name)
                ->label(__($label))
                // One line for the three sides: under the first of them.
                ->helperText($name === $names[0] ? __('delivery.hints.side_unit') : null)
                ->inputMode('decimal')
                ->maxLength(8)
                ->requiredWith(implode(',', $others))
                ->validationMessages(['required_with' => __('delivery.errors.three_sides')])
                ->rules([self::rule(Measure::mmFromCm(...), __('delivery.errors.side_value'))])
                ->formatStateUsing(fn (mixed $state): ?string => is_int($state) ? Measure::cmFromMm($state) : null)
                ->dehydrateStateUsing(fn (mixed $state): ?int => filled($state) ? Measure::mmFromCm((string) $state) : null)
                ->visible(fn (): bool => self::visible());
        }, $names, $labels);
    }

    /**
     * @param  Closure(string): int  $parse
     */
    private static function rule(Closure $parse, string $message): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($parse, $message): void {
            try {
                if (filled($value)) {
                    $parse((string) $value);
                }
            } catch (InvalidArgumentException) {
                $fail($message);
            }
        };
    }
}
