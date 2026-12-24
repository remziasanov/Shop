<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Schemas;

use App\Models\StockReceipt;
use App\Support\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The card of a document (RC-10); read only.
 */
final class StockReceiptInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $entry = fn (string $name): TextEntry => TextEntry::make($name)->label(__('receiving.fields.'.$name))->placeholder('—');

        return $schema->components([
            Section::make(__('receiving.sections.document'))->columns(3)->columnSpanFull()->schema([
                $entry('number'),
                $entry('status')->badge()->formatStateUsing(fn (StockReceipt $record): string => $record->status->label())
                    ->color(fn (StockReceipt $record): string => ['draft' => 'gray', 'posted' => 'success', 'cancelled' => 'danger'][$record->status->value]),
                $entry('supplier'),
                $entry('supplier_doc_number'),
                $entry('supplier_doc_date')->date('d.m.Y'),
                $entry('comment'),
                $entry('update_costs')->formatStateUsing(fn (bool $state): string => __($state ? 'receiving.yes' : 'receiving.no')),
                $entry('start_tracking')->formatStateUsing(fn (bool $state): string => __($state ? 'receiving.yes' : 'receiving.no')),
                $entry('created_at')->dateTime('d.m.Y H:i'),
                TextEntry::make('createdBy.name')->label(__('receiving.fields.created_by'))->placeholder('—'),
                $entry('posted_at')->dateTime('d.m.Y H:i'),
                TextEntry::make('postedBy.name')->label(__('receiving.fields.posted_by'))->placeholder('—'),
                $entry('cancelled_at')->dateTime('d.m.Y H:i')->visible(fn (StockReceipt $record): bool => $record->cancelled_at !== null),
                $entry('cancel_reason')->visible(fn (StockReceipt $record): bool => $record->cancelled_at !== null),
            ]),
            Section::make(__('receiving.sections.totals'))->columns(3)->columnSpanFull()->schema([
                $entry('items_count'),
                $entry('units_count'),
                $entry('total')->formatStateUsing(fn (string $state): string => Money::format(Money::fromRubles($state))),
            ]),
        ]);
    }
}
