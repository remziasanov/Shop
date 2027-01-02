<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Actions;

use App\Exceptions\StockOperationException;
use App\Models\User;
use App\Services\Stock\Stockable;
use App\Services\Stock\StockAdjuster;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\UnitSearch;
use App\Settings\WarehouseSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * «Корректировка остатка» (SJ-11): in the product card, in a variant row and in the global journal (where the unit is
 * picked in the form). Needs the journal switch, `stock.adjust` and `products.update`.
 */
final class AdjustStockAction
{
    /**
     * @param  (Closure(?Model): ?Stockable)|null  $unit  the unit of the action; null = picked in the form
     */
    public static function make(?Closure $unit = null, string $name = 'adjustStock'): Action
    {
        return Action::make($name)
            ->label(__('stock_journal.adjust.action'))
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->modalDescription(__('help_actions.catalog.stock_adjust'))
            ->visible(function (?Model $record) use ($unit): bool {
                if (! self::allowed()) {
                    return false;
                }

                // A unit without stock tracking cannot be adjusted.
                return $unit === null || $unit($record)?->availableQty() !== null;
            })
            ->modalHeading(__('stock_journal.adjust.action'))
            ->modalSubmitActionLabel(__('stock_journal.adjust.submit'))
            ->schema(fn (): array => self::schema($unit === null))
            ->action(function (array $data, ?Model $record) use ($unit): void {
                abort_unless(self::allowed(), 403);
                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                $stockable = $unit === null ? app(UnitSearch::class)->find((string) ($data['unit'] ?? '')) : $unit($record);

                if ($stockable === null) {
                    Notification::make()->danger()->title(__('stock_journal.adjust.errors.unit'))->send();

                    throw new Halt;
                }

                try {
                    $stock = app(StockAdjuster::class)->adjust(
                        $stockable,
                        (int) $data['value'],
                        ($data['mode'] ?? 'change') === 'change',
                        (string) $data['reason'],
                        $data['comment'] ?? null,
                        $user,
                    );
                } catch (StockOperationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    throw new Halt;
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->send();

                    throw new Halt;
                }

                Notification::make()->success()->title(__('stock_journal.adjust.done', ['stock' => $stock]))->send();
            });
    }

    public static function allowed(): bool
    {
        $permissions = app(PermissionService::class);

        return app(WarehouseSettings::class)->journal_enabled
            && $permissions->allowsCurrent('stock.adjust')
            && $permissions->allowsCurrent('products.update');
    }

    /**
     * @return list<Component>
     */
    private static function schema(bool $pickUnit): array
    {
        return [
            ...($pickUnit ? [
                Select::make('unit')
                    ->label(__('stock_journal.adjust.unit'))->helperText(__('stock_journal.hints.unit'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => app(UnitSearch::class)->search($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => app(UnitSearch::class)->title((string) $value))
                    ->required(),
            ] : []),
            Radio::make('mode')
                ->label(__('stock_journal.adjust.mode'))->helperText(__('stock_journal.hints.mode'))
                ->options(['change' => __('stock_journal.adjust.modes.change'), 'set' => __('stock_journal.adjust.modes.set')])
                ->default('change')
                ->inline()
                ->live()
                ->required(),
            TextInput::make('value')
                ->label(fn (Get $get): string => __('stock_journal.adjust.value.'.($get('mode') === 'set' ? 'set' : 'change')))->helperText(fn (Get $get): string => $get('mode') === 'set' ? __('stock_journal.hints.value_set') : __('stock_journal.hints.value_change'))
                ->numeric()->integer()
                ->minValue(fn (Get $get): int => $get('mode') === 'set' ? 0 : -2_000_000_000)
                ->maxValue(2_000_000_000)
                ->required(),
            Select::make('reason')
                ->label(__('stock_journal.adjust.reason'))->helperText(__('stock_journal.hints.reason'))
                ->options(fn (): array => array_combine(app(WarehouseSettings::class)->adjustment_reasons, app(WarehouseSettings::class)->adjustment_reasons))
                ->live()
                ->native(false)
                ->required(),
            Textarea::make('comment')
                ->label(__('stock_journal.adjust.comment'))->helperText(__('stock_journal.hints.comment'))
                ->maxLength(StockAdjuster::MAX_COMMENT)
                ->required(fn (Get $get): bool => app(StockAdjuster::class)->needsComment($get('reason'))),
        ];
    }
}
