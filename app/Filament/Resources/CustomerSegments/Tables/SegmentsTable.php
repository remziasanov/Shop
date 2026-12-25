<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Tables;

use App\Enums\SegmentBuildState;
use App\Models\CustomerSegment;
use App\Services\Segments\SegmentReferences;
use App\Services\Segments\SegmentUsage;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of segments (SG-07): at most 8 queries whatever the number of rows (NF-118).
 */
final class SegmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount([
                'promoCodes',
                'mailings as active_mailings_count' => fn (Builder $mailings) => $mailings->whereIn('status', SegmentUsage::activeMailingStatuses()),
            ]))
            ->columns([
                TextColumn::make('name')->label(__('segments.fields.name'))->weight('bold')->sortable()->searchable(),
                TextColumn::make('members_count')->label(__('segments.fields.members'))->placeholder('—')->sortable(),
                TextColumn::make('built_at')->label(__('segments.fields.built_at'))->dateTime('d.m.Y H:i')->placeholder(__('segments.never_built'))->sortable(),
                TextColumn::make('used_in')->label(__('segments.fields.usage'))->placeholder('—')->listWithLineBreaks()
                    ->state(fn (CustomerSegment $record): array => self::usage($record)),
                IconColumn::make('is_active')->label(__('segments.fields.is_active'))->boolean(),
                TextColumn::make('state')->label(__('segments.fields.state'))->badge()
                    ->state(function (CustomerSegment $record, $livewire): string {
                        app(SegmentReferences::class)->preload($livewire->getTableRecords());

                        return self::state($record);
                    })
                    ->color(fn (CustomerSegment $record): string => self::stateColor($record)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('name');
    }

    public static function state(CustomerSegment $segment): string
    {
        return match (true) {
            app(SegmentReferences::class)->needsFix($segment) => __('segments.states.needs_fix'),
            $segment->build_state === SegmentBuildState::Building => __('segments.states.building'),
            $segment->build_state === SegmentBuildState::Failed => __('segments.states.failed'),
            $segment->built_at === null => __('segments.states.new'),
            default => __('segments.states.ready'),
        };
    }

    public static function stateColor(CustomerSegment $segment): string
    {
        return match (true) {
            app(SegmentReferences::class)->needsFix($segment), $segment->build_state === SegmentBuildState::Failed => 'danger',
            $segment->build_state === SegmentBuildState::Building => 'info',
            $segment->built_at === null => 'gray',
            default => 'success',
        };
    }

    /**
     * Counts come with the list query; the chains are read from the settings.
     *
     * @return list<string>
     */
    private static function usage(CustomerSegment $segment): array
    {
        $uses = [];

        if ($segment->getAttribute('promo_codes_count') > 0) {
            $uses[] = __('segments.usage.codes', ['count' => $segment->getAttribute('promo_codes_count')]);
        }

        if ($segment->getAttribute('active_mailings_count') > 0) {
            $uses[] = __('segments.usage.mailings', ['count' => $segment->getAttribute('active_mailings_count')]);
        }

        foreach (app(SegmentUsage::class)->chains($segment->id) as $chain) {
            $uses[] = __('segments.usage.chain', ['name' => $chain->label()]);
        }

        return $uses;
    }
}
