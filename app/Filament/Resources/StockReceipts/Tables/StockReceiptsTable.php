<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Tables;

use App\Enums\StockDocumentStatus;
use App\Models\StockReceipt;
use App\Support\Money;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of receipts (RC-10): filters by state and period, search by number, supplier, the supplier's document and the
 * article of a line.
 */
final class StockReceiptsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('postedBy:id,name'))
            ->splitSearchTerms(false)
            ->columns([
                TextColumn::make('number')
                    ->label(__('receiving.fields.number'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::search($query, $search)),
                TextColumn::make('created_at')->label(__('receiving.fields.date'))->dateTime('d.m.Y'),
                TextColumn::make('supplier')->label(__('receiving.fields.supplier'))->placeholder('—')->wrap(),
                TextColumn::make('status')
                    ->label(__('receiving.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (StockReceipt $record): string => $record->status->label())
                    ->color(fn (StockReceipt $record): string => ['draft' => 'gray', 'posted' => 'success', 'cancelled' => 'danger'][$record->status->value]),
                TextColumn::make('items_count')->label(__('receiving.fields.items_count'))->alignEnd(),
                TextColumn::make('units_count')->label(__('receiving.fields.units_count'))->alignEnd(),
                TextColumn::make('total')
                    ->label(__('receiving.fields.total'))
                    ->formatStateUsing(fn (string $state): string => Money::format(Money::fromRubles($state)))
                    ->alignEnd(),
                TextColumn::make('postedBy.name')->label(__('receiving.fields.posted_by'))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('receiving.fields.status'))->options(StockDocumentStatus::options()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('receiving.filters.from')),
                        DatePicker::make('until')->label(__('receiving.filters.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=', $data['from'].' 00:00:00'))
                        ->when(filled($data['until'] ?? null), fn (Builder $q) => $q->where('created_at', '<=', substr((string) $data['until'], 0, 10).' 23:59:59'))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    /**
     * @param  Builder<StockReceipt>  $query
     * @return Builder<StockReceipt>
     */
    private static function search(Builder $query, string $search): Builder
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';

        return $query->where(fn (Builder $q) => $q
            ->whereRaw("number like ? escape '!'", [$like])
            ->orWhereRaw("supplier like ? escape '!'", [$like])
            ->orWhereRaw("supplier_doc_number like ? escape '!'", [$like])
            ->orWhereHas('items', fn (Builder $items) => $items->whereRaw("sku like ? escape '!'", [$like])));
    }
}
