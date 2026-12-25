<?php

declare(strict_types=1);

namespace App\Filament\Resources\Mailings\Schemas;

use App\Enums\MailingAudience;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Models\Mailing;
use App\Services\Marketing\Mailings\MailingFigures;
use App\Services\Marketing\Mailings\MailingService;
use App\Support\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The card of a mailing: its state and figures (ML-21).
 */
final class MailingInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $started = fn (Mailing $record): bool => ! in_array($record->status, [MailingStatus::Draft, MailingStatus::Preparing], true);
        // Every entry asks for the figures: they are counted once per card (NF-118).
        $counted = new \WeakMap;
        $figures = function (Mailing $record) use ($counted): array {
            return $counted[$record] ??= app(MailingFigures::class)->for($record);
        };
        $entry = fn (string $name, \Closure $state): TextEntry => TextEntry::make($name)->label(__('mailings.stats.'.$name))->state($state);
        $status = fn (MarketingMessageStatus $status): \Closure => fn (Mailing $record): int => $figures($record)['statuses'][$status->value] ?? 0;

        return $schema->columns(1)->components([
            Section::make()->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('status')->label(__('mailings.fields.status'))->badge()->formatStateUsing(fn (MailingStatus $state): string => $state->label()),
                TextEntry::make('code')->label(__('mailings.fields.code')),
                TextEntry::make('channels')->label(__('mailings.fields.channels'))
                    ->state(fn (Mailing $record): string => implode(', ', array_map(fn (string $value): string => MarketingChannel::from($value)->label(), $record->channels))),
                TextEntry::make('audience')->label(__('mailings.fields.audience'))
                    ->state(fn (Mailing $record): string => $record->audience === MailingAudience::Segment
                        ? ($record->segment !== null ? __('mailings.audience.segment_name', ['name' => $record->segment->name]) : __('mailings.audience.segment_deleted'))
                        : __('mailings.audience.all')),
                TextEntry::make('subject')->label(__('mailings.fields.subject'))->placeholder('—'),
                TextEntry::make('scheduled_at')->label(__('mailings.fields.scheduled_at'))->dateTime('d.m.Y H:i')->placeholder(__('mailings.hints.now')),
                TextEntry::make('error')->label(__('mailings.stats.error'))->color('danger')->columnSpanFull()
                    ->state(fn (Mailing $record): ?string => $record->prepare_state['error'] ?? null)
                    ->visible(fn (Mailing $record): bool => isset($record->prepare_state['error'])),
                TextEntry::make('preparing')->hiddenLabel()->columnSpanFull()->state(__('mailings.hints.preparing'))
                    ->visible(fn (Mailing $record): bool => $record->status === MailingStatus::Preparing),
            ]),
            Section::make(__('mailings.stats.title'))->description(__('mailings.stats.sent_hint'))->visible($started)
                ->columns(['default' => 2, 'md' => 4])->schema([
                    $entry('progress', fn (Mailing $record): string => __('mailings.stats.progress_value', [
                        'sent' => $status(MarketingMessageStatus::Sent)($record),
                        'total' => max($record->recipients_count, $figures($record)['total']),
                    ])),
                    $entry('estimate', function (Mailing $record) use ($figures): string {
                        $left = ($figures($record)['statuses'][MarketingMessageStatus::Queued->value] ?? 0) + ($figures($record)['statuses'][MarketingMessageStatus::Sending->value] ?? 0);

                        return $record->status === MailingStatus::Sending && $left > 0
                            ? __('mailings.stats.left', ['time' => app(MailingService::class)->estimate($left)])
                            : ($record->finished_at?->format('d.m.Y H:i') ?? '—');
                    }),
                    $entry('queued', fn (Mailing $record): int => $status(MarketingMessageStatus::Queued)($record) + $status(MarketingMessageStatus::Sending)($record)),
                    $entry('sent', $status(MarketingMessageStatus::Sent)),
                    $entry('failed', $status(MarketingMessageStatus::Failed)),
                    $entry('unknown', $status(MarketingMessageStatus::Unknown)),
                    $entry('cancelled', $status(MarketingMessageStatus::Cancelled)),
                    $entry('skipped', $status(MarketingMessageStatus::Skipped)),
                    $entry('reasons', function (Mailing $record) use ($figures): string {
                        $parts = [];

                        foreach ($figures($record)['reasons'] as $reason => $count) {
                            $parts[] = (MarketingSkipReason::tryFrom($reason)?->label() ?? $reason).': '.$count;
                        }

                        return $parts === [] ? '—' : implode(', ', $parts);
                    })->columnSpanFull(),
                    $entry('unsubscribed', fn (Mailing $record): int => $figures($record)['unsubscribed']),
                    $entry('clicks', fn (Mailing $record): string => __('mailings.stats.clicks_value', [
                        'clicks' => $figures($record)['clicks'], 'unique' => $figures($record)['unique_clicks'],
                    ])),
                    $entry('orders_link', fn (Mailing $record): string => $figures($record)['orders_link'].' · '.Money::format($figures($record)['orders_link_sum'])),
                    $entry('orders_after', fn (Mailing $record): string => $figures($record)['orders_after'].' · '.Money::format($figures($record)['orders_after_sum'])),
                    $entry('codes_used', fn (Mailing $record): int => $figures($record)['codes_used']),
                ]),
        ]);
    }
}
