<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketingMessages;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Filament\Resources\MarketingMessages\Pages\ListMarketingMessages;
use App\Filament\Resources\MarketingMessages\Tables\MarketingMessagesTable;
use App\Filament\Support\EmptyState;
use App\Models\Mailing;
use App\Models\MarketingMessage;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * «Продвижение → Журнал сообщений» (ML-11): read only; access by MarketingMessagePolicy.
 */
class MarketingMessageResource extends Resource
{
    protected static ?string $model = MarketingMessage::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?string $slug = 'marketing-messages';

    protected static ?int $navigationSort = 90;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('reengagement.log.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('reengagement.log.title');
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply(MarketingMessagesTable::configure($table, withCustomer: true), 'marketing_messages', [], ['period' => fn (array $state): bool => ($state['from'] ?? null) !== now()->subDays(7)->toDateString() && filled($state['from'] ?? null)
                || filled($state['until'] ?? null)])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customer:id,uuid,name,anonymized_at'))
            ->filters([
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('reengagement.log.from'))->default(fn (): string => now()->subDays(7)->toDateString()),
                        DatePicker::make('until')->label(__('reengagement.log.to')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $query): Builder => $query->where('created_at', '>=', $data['from'].' 00:00:00'))
                        ->when(filled($data['until'] ?? null), fn (Builder $query): Builder => $query->where('created_at', '<=', $data['until'].' 23:59:59'))),
                SelectFilter::make('kind')
                    ->label(__('reengagement.log.kind'))
                    ->options(array_combine(
                        array_map(fn (MarketingMessageKind $kind): string => $kind->value, MarketingMessageKind::cases()),
                        array_map(fn (MarketingMessageKind $kind): string => $kind->label(), MarketingMessageKind::cases()),
                    )),
                SelectFilter::make('channel')->label(__('reengagement.log.channel'))->options(MarketingChannel::options()),
                SelectFilter::make('status')->label(__('reengagement.log.status'))->options(MarketingMessageStatus::options()),
                SelectFilter::make('mailing_id')
                    ->label(__('reengagement.log.mailing'))
                    ->options(fn (): array => Mailing::query()->orderByDesc('id')->limit(100)->pluck('name', 'id')->all()),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListMarketingMessages::route('/')];
    }
}
