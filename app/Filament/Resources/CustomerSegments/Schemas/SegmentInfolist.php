<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Schemas;

use App\Enums\SegmentConditionType;
use App\Filament\Resources\CustomerSegments\Tables\SegmentsTable;
use App\Models\CustomerSegment;
use App\Services\Segments\SegmentUsage;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class SegmentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('name')->label(__('segments.fields.name'))->weight('bold'),
                TextEntry::make('members_count')->label(__('segments.fields.members'))->placeholder('—'),
                TextEntry::make('built_at')->label(__('segments.fields.built_at'))->dateTime('d.m.Y H:i')->placeholder(__('segments.never_built')),
                TextEntry::make('state')->label(__('segments.fields.state'))->badge()
                    ->state(fn (CustomerSegment $record): string => SegmentsTable::state($record))
                    ->color(fn (CustomerSegment $record): string => SegmentsTable::stateColor($record)),
                TextEntry::make('conditions_list')->label(__('segments.fields.conditions'))->listWithLineBreaks()
                    ->state(fn (CustomerSegment $record): array => array_map(
                        fn (array $item): string => SegmentConditionType::tryFrom((string) ($item['type'] ?? ''))?->label() ?? '—',
                        $record->conditions,
                    )),
                TextEntry::make('used_in')->label(__('segments.fields.usage'))->listWithLineBreaks()->placeholder('—')
                    ->state(fn (CustomerSegment $record): array => app(SegmentUsage::class)->of($record)),
                TextEntry::make('description')->label(__('segments.fields.description'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }
}
