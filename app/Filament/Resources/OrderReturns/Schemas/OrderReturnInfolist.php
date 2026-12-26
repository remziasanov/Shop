<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Schemas;

use App\Enums\StockDocumentStatus;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\OrderReturn;
use App\Services\Orders\PaymentLedger;
use App\Services\Returns\ReturnPresenter;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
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
                    ->color(fn (OrderReturn $record): string => $record->status->color()),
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
                // One view for all lines: an entry per cell does not fit the memory of the hosting at 500 lines.
                ViewEntry::make('lines')
                    ->hiddenLabel()
                    ->view('filament.returns.items')
                    ->viewData(fn (OrderReturn $record): array => ['items' => $record->items()->with(['orderItem', 'component'])->get()]),
            ]),
            Section::make(__('returns.form.section_money'))->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('goods_amount')->label(__('returns.fields.goods_amount'))->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->goods_amount)),
                TextEntry::make('delivery_refund')->label(__('returns.fields.delivery_refund'))->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->delivery_refund)),
                TextEntry::make('refund_amount')->label(__('returns.fields.refund_amount'))->weight('bold')->state(fn (OrderReturn $record): string => ReturnPresenter::money($record->refund_amount)),
                TextEntry::make('certificate_split')->hiddenLabel()->columnSpanFull()->listWithLineBreaks()
                    ->state(fn (OrderReturn $record): array => ReturnPresenter::tenderLines($record->order, $record))
                    ->visible(fn (OrderReturn $record): bool => (float) $record->certificate_refund > 0),
                TextEntry::make('points_split')->hiddenLabel()->columnSpanFull()
                    ->state(fn (OrderReturn $record): string => __('returns.tender.points', ['restore' => $record->points_restored, 'revoke' => $record->points_revoked]))
                    ->visible(fn (OrderReturn $record): bool => $record->points_restored > 0 || $record->points_revoked > 0),
                // RT-13: read from the linked operation; without payment marks only the amount and where to switch them on.
                TextEntry::make('money')->label(__('returns.fields.money'))
                    ->state(fn (OrderReturn $record): string => app(OrderDeskSettings::class)->payments_enabled
                        ? ReturnPresenter::refundState($record)
                        : __('returns.money.to_return', ['amount' => Money::format(PaymentLedger::moneyPart($record))]))
                    ->helperText(fn (): ?string => app(OrderDeskSettings::class)->payments_enabled ? null : __('returns.money.enable_hint'))
                    ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted),
                TextEntry::make('online_note')->hiddenLabel()->columnSpanFull()->color('gray')
                    ->state(__('returns.money.online_note'))
                    ->visible(fn (OrderReturn $record): bool => $record->status === StockDocumentStatus::Posted),
            ]),
        ]);
    }
}
