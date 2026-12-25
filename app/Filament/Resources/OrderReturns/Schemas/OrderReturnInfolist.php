<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Schemas;

use App\Enums\StockDocumentStatus;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Services\Returns\ReturnPresenter;
use App\Settings\OrderDeskSettings;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The card of a return: header, lines, amounts and the state of the money (RT-13).
 */
final class OrderReturnInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('returns.form.section_header'))->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('number')->label(__('returns.fields.number'))->weight('bold'),
                TextEntry::make('status')->label(__('returns.fields.status'))->badge()
                    ->state(fn (OrderReturn $record): string => $record->status->label())
                    ->color(fn (OrderReturn $record): string => ['draft' => 'gray', 'posted' => 'success', 'cancelled' => 'danger'][$record->status->value]),
                TextEntry::make('order_number')->label(__('returns.fields.order'))
                    ->state(fn (OrderReturn $record): string => $record->order->number)
                    ->url(fn (OrderReturn $record): ?string => $record->order->trashed() ? null : OrderResource::getUrl('view', ['record' => $record->order])),
                TextEntry::make('reason')->label(__('returns.fields.reason'))->state(fn (OrderReturn $record): string => $record->reason->label()),
                TextEntry::make('reason_comment')->label(__('returns.fields.reason_comment'))->placeholder('—'),
                TextEntry::make('created_at')->label(__('returns.fields.created_at'))->dateTime('d.m.Y H:i'),
                TextEntry::make('posted')->label(__('returns.fields.posted_at'))->placeholder('—')
                    ->state(fn (OrderReturn $record): ?string => $record->posted_at === null ? null : $record->posted_at->format('d.m.Y H:i').' · '.($record->postedBy->name ?? '—')),
                TextEntry::make('cancel_reason')->label(__('returns.fields.cancel_reason'))->placeholder('—')
                    ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Cancelled),
            ]),
            Section::make(__('returns.form.section_lines'))->schema([
                RepeatableEntry::make('items')
                    ->hiddenLabel()
                    ->state(fn (OrderReturn $record) => $record->items()->with('orderItem')->get())
                    ->table([
                        TableColumn::make(__('returns.preview.position')),
                        TableColumn::make(__('returns.fields.qty'))->alignEnd(),
                        TableColumn::make(__('returns.fields.disposition')),
                        TableColumn::make(__('returns.fields.restocked'))->alignEnd(),
                        TableColumn::make(__('returns.fields.amount'))->alignEnd(),
                    ])
                    ->schema([
                        TextEntry::make('title')->state(fn (OrderReturnItem $record): string => $record->orderItem?->sku.' — '.$record->orderItem?->displayName()),
                        TextEntry::make('qty'),
                        TextEntry::make('disposition')->state(fn (OrderReturnItem $record): string => $record->disposition->label()),
                        TextEntry::make('restocked_qty'),
                        TextEntry::make('amount')->state(fn (OrderReturnItem $record): string => ReturnPresenter::money($record->amount)),
                    ]),
            ]),
            Section::make(__('returns.form.section_money'))->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('goods_amount')->label(__('returns.fields.goods_amount'))->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->goods_amount)),
                TextEntry::make('delivery_refund')->label(__('returns.fields.delivery_refund'))->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->delivery_refund)),
                TextEntry::make('refund_amount')->label(__('returns.fields.refund_amount'))->weight('bold')->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->refund_amount)),
                // RT-13: read from the linked operation; without payment marks only the amount and where to switch them on.
                TextEntry::make('money')->label(__('returns.fields.money'))
                    ->state(fn (OrderReturn $record): string => app(OrderDeskSettings::class)->payments_enabled
                        ? ReturnPresenter::refundState($record)
                        : __('returns.money.to_return', ['amount' => ReturnPresenter::money($record->refund_amount)]))
                    ->helperText(fn (): ?string => app(OrderDeskSettings::class)->payments_enabled ? null : __('returns.money.enable_hint'))
                    ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted),
                TextEntry::make('online_note')->hiddenLabel()->columnSpanFull()->color('gray')
                    ->state(__('returns.money.online_note'))
                    ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted),
            ]),
        ]);
    }
}
