<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleGuard;
use Filament\Actions\BulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\LazyCollection;

/**
 * BN-49, BN-07: what the product list and card show and ask because of bundles. Nothing while bundles are off.
 */
final class BundleTable
{
    public static function enabled(): bool
    {
        return app(BundleFeatures::class)->enabled();
    }

    /** «Комплект», with the reason when it needs attention. */
    public static function nameNote(Product $record): ?string
    {
        if (! $record->isBundle() || ! self::enabled()) {
            return null;
        }

        $note = __('bundles.kinds.bundle').($record->bundle_has_choice ? ' · '.__('bundles.choice.admin.with_choice') : '');

        return $record->bundle_issue === null ? $note : $note.' · '.$record->bundle_issue->label();
    }

    public static function stockState(Product $record): string
    {
        return $record->stock_qty === null ? __('bundles.admin.stock_any') : __('bundles.admin.stock', ['qty' => $record->stock_qty]);
    }

    /**
     * @return list<SelectFilter|Filter>
     */
    public static function filters(): array
    {
        return [
            SelectFilter::make('kind')
                ->label(__('bundles.admin.type'))
                ->options(ProductKind::options())
                ->visible(fn (): bool => self::enabled()),
            Filter::make('bundle_attention')
                ->label(__('bundles.admin.attention'))
                ->query(fn (Builder $query) => $query->where('products.kind', ProductKind::Bundle->value)->whereNotNull('products.bundle_issue'))
                ->visible(fn (): bool => self::enabled()),
            Filter::make('bundle_choice')
                ->label(__('bundles.choice.admin.filter'))
                ->query(fn (Builder $query) => $query->where('products.bundle_has_choice', true))
                ->visible(fn (): bool => app(BundleFeatures::class)->choiceAllowed()),
        ];
    }

    /**
     * «Входит в комплекты: …» before a component is switched off or deleted.
     *
     * @param  list<int>  $productIds
     */
    public static function warning(array $productIds): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $bundles = app(BundleGuard::class)->bundlesOfProducts($productIds);

        return $bundles === [] ? null : __('bundles.admin.used_in_confirm', ['bundles' => BundleGuard::text($bundles)]);
    }

    /**
     * The warning for the records selected in the list; while bundles are off nothing of the selection is read.
     */
    public static function selectionWarning(BulkAction $action): ?string
    {
        return self::enabled()
            ? self::warning(array_values($action->getSelectedRecordsQuery()->toBase()->pluck('products.id')->map(fn (mixed $id): int => (int) $id)->all()))
            : null;
    }

    public static function guardForceDelete(ForceDeleteAction $action): ForceDeleteAction
    {
        return $action->before(function (ForceDeleteAction $action, Product $record): void {
            self::halt([$record->id]) && $action->halt();
        });
    }

    public static function guardForceDeleteBulk(ForceDeleteBulkAction $action): ForceDeleteBulkAction
    {
        return $action->before(function (ForceDeleteBulkAction $action, Collection|LazyCollection $records): void {
            self::halt(array_values($records->map(fn (mixed $record): int => (int) $record->getKey())->all())) && $action->halt();
        });
    }

    /**
     * @param  list<int>  $productIds
     */
    private static function halt(array $productIds): bool
    {
        $bundles = app(BundleGuard::class)->bundlesOfProducts($productIds);

        if ($bundles === []) {
            return false;
        }

        Notification::make()->danger()->title(__('bundles.errors.delete_component', ['bundles' => BundleGuard::text($bundles)]))->send();

        return true;
    }
}
