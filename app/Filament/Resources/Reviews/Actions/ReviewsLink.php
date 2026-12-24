<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Actions;

use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Review;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * RV-12: «Отзывы (N)» on the card of a customer or a product, leading to the filtered list.
 */
final class ReviewsLink
{
    /**
     * @param  'customer_id'|'product_id'  $column
     */
    public static function make(string $column): Action
    {
        $count = fn (Model $record): int => Review::query()->where($column, $record->getKey())->count();

        return Action::make('reviews')
            ->label(fn (Model $record): string => __('reviews.admin.counter', ['count' => $count($record)]))
            ->icon(Heroicon::OutlinedStar)
            ->color('gray')
            ->visible(fn (): bool => ReviewResource::canAccess())
            ->url(fn (Model $record): string => ReviewResource::getUrl('index', [
                'tab' => 'all',
                'filters' => [$column => ['value' => $record->getKey()]],
            ]));
    }
}
