<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Warehouse;

use App\Filament\Support\FeatureStatus;
use App\Services\Stock\StockJournalPruner;
use App\Settings\WarehouseSettings;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * «Журнал» (SJ-10, SJ-11, SJ-16). Part 2 of stage 29 adds the journal screens and makes the tab live: until then the
 * switch would promise what does not exist. The rows are written all the same.
 */
final class JournalTab
{
    public const MAX_REASONS = 20;

    public const MIN_RETENTION_MONTHS = 3;

    /** Whether the feature exists. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('journal')
            ->label(__('warehouse.settings.tabs.journal'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('stock_journal'),
                Toggle::make('journal_enabled')
                    ->label(__('warehouse.settings.fields.journal_enabled'))
                    ->helperText(__('warehouse.settings.hints.journal_enabled')),
                TextInput::make('journal_retention_months')
                    ->label(__('warehouse.settings.fields.journal_retention_months'))
                    ->helperText(__('warehouse.settings.hints.journal_retention_months'))
                    ->numeric()->integer()->minValue(0)->maxValue(1200)->required()
                    ->live(onBlur: true)
                    ->rule(static fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if ((int) $value > 0 && (int) $value < self::MIN_RETENTION_MONTHS) {
                            $fail(__('warehouse.settings.errors.retention_min', ['min' => self::MIN_RETENTION_MONTHS]));
                        }
                    }),
                // SJ-16: a shorter term deletes rows at the next cleanup: the number is shown and confirmed.
                Checkbox::make('journal_retention_confirm')
                    ->label(fn (Get $get): string => __('warehouse.settings.fields.journal_retention_confirm', ['count' => self::rowsToDelete($get('journal_retention_months'))]))
                    ->visible(fn (Get $get): bool => self::rowsToDelete($get('journal_retention_months')) > 0)
                    ->accepted()
                    ->dehydrated(false),
                TagsInput::make('adjustment_reasons')
                    ->label(__('warehouse.settings.fields.adjustment_reasons'))
                    ->helperText(__('warehouse.settings.hints.adjustment_reasons'))
                    ->required()
                    ->live()
                    ->nestedRecursiveRules(['string', 'max:100'])
                    ->rule('max:'.self::MAX_REASONS),
                // SJ-11: which reason needs a comment. A renamed reason leaves a value that is not in the list, so the
                // form asks to choose again instead of silently dropping the rule.
                Select::make('adjustment_comment_reason')
                    ->label(__('warehouse.settings.fields.adjustment_comment_reason'))
                    ->helperText(__('warehouse.settings.hints.adjustment_comment_reason'))
                    ->options(fn (Get $get): array => self::reasonOptions($get('adjustment_reasons')))
                    ->native(false),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function reasonOptions(mixed $reasons): array
    {
        $reasons = array_values(array_filter(array_map(fn (mixed $reason): string => trim((string) $reason), (array) $reasons), fn (string $reason): bool => $reason !== ''));

        return array_combine($reasons, $reasons);
    }

    /**
     * Rows the cleanup would delete only because the term became shorter than the stored one.
     */
    private static function rowsToDelete(mixed $months): int
    {
        $months = is_numeric($months) ? (int) $months : 0;
        $stored = app(WarehouseSettings::class)->journal_retention_months;

        if ($months < self::MIN_RETENTION_MONTHS || ($stored > 0 && $months >= $stored)) {
            return 0;
        }

        return app(StockJournalPruner::class)->countOlderThan($months);
    }
}
