<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Schemas;

use App\Settings\WarehouseSettings;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The header of a draft (RC-02); the lines are a table of their own.
 */
final class StockReceiptForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('receiving.sections.document'))->columns(3)->columnSpanFull()->schema([
                TextInput::make('supplier')->label(__('receiving.fields.supplier'))->helperText(__('receiving.hints.supplier'))->maxLength(150),
                TextInput::make('supplier_doc_number')->label(__('receiving.fields.supplier_doc_number'))->helperText(__('receiving.hints.supplier_doc_number'))->maxLength(60),
                DatePicker::make('supplier_doc_date')->label(__('receiving.fields.supplier_doc_date'))->maxDate(now()),
                Textarea::make('comment')->label(__('receiving.fields.comment'))->maxLength(500)->columnSpanFull(),
                Toggle::make('update_costs')
                    ->label(__('receiving.fields.update_costs'))
                    ->helperText(__('receiving.hints.update_costs'))
                    ->default(fn (): bool => app(WarehouseSettings::class)->receiving_update_costs),
                Toggle::make('start_tracking')
                    ->label(__('receiving.fields.start_tracking'))
                    ->helperText(__('receiving.hints.start_tracking')),
            ]),
        ]);
    }
}
