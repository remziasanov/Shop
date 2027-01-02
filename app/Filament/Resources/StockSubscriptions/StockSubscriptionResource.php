<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockSubscriptions;

use App\Enums\StockSubscriptionChannel;
use App\Filament\Pages\BackInStockCluster;
use App\Filament\Resources\StockDemand\StockDemandResource;
use App\Filament\Resources\StockSubscriptions\Pages\ListStockSubscriptions;
use App\Filament\Support\EmptyState;
use App\Models\Customer;
use App\Models\StockSubscription;
use App\Services\Customers\EmailNormalizer;
use App\Services\Stock\StockSubscriptionAdminService;
use App\Support\PiiMask;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * BS-10, the «Подписки» tab: every request, the recipient masked without `customers.view`. Requests can be deleted
 * (also all of one address, on its owner's demand) but never created or edited here.
 */
class StockSubscriptionResource extends Resource
{
    protected static ?string $model = StockSubscription::class;

    protected static ?string $cluster = BackInStockCluster::class;

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'subscriptions';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationLabel(): string
    {
        return __('back_in_stock.admin.tabs.subscriptions');
    }

    public static function getModelLabel(): string
    {
        return __('back_in_stock.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('back_in_stock.admin.plural');
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'stock_subscriptions')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['product', 'variant', 'customer', 'telegramAccount']))
            ->defaultSort('id', 'desc')
            ->searchPlaceholder(__('back_in_stock.admin.filters.email'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('back_in_stock.admin.columns.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('product.name')
                    ->label(__('back_in_stock.admin.columns.product'))
                    ->description(fn (StockSubscription $record, HasTable $livewire): ?string => StockDemandResource::variantLabels($livewire)[$record->variant_id] ?? null)
                    ->wrap(),
                TextColumn::make('channel')
                    ->label(__('back_in_stock.admin.columns.channel'))
                    ->formatStateUsing(fn (StockSubscriptionChannel $state): string => $state->label()),
                TextColumn::make('recipient')
                    ->label(__('back_in_stock.admin.columns.recipient'))
                    ->state(fn (StockSubscription $record): string => self::recipient($record))
                    // Exact address only: a partial search would reveal masked ones piece by piece.
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $email = EmailNormalizer::normalizeOrLower($search);

                        return $query->where(fn (Builder $q) => $q
                            ->where('stock_subscriptions.recipient_key', StockSubscription::emailKey($email))
                            ->orWhereHas('customer', fn (Builder $customer) => $customer->where('email', $email)));
                    }),
                TextColumn::make('state')
                    ->label(__('back_in_stock.admin.columns.state'))
                    ->badge()
                    ->state(fn (StockSubscription $record): string => __('back_in_stock.admin.states.'.self::state($record)))
                    ->color(fn (StockSubscription $record): string => ['waiting' => 'warning', 'notified' => 'success', 'failed' => 'danger', 'expired' => 'gray'][self::state($record)]),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label(__('back_in_stock.admin.columns.state'))
                    ->options(fn (): array => (array) __('back_in_stock.admin.states'))
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'waiting' => $query->whereNull('notified_at')->where('expires_at', '>', now()),
                        'notified' => $query->whereNotNull('notified_at')->whereNull('failed_at'),
                        'failed' => $query->whereNotNull('failed_at'),
                        'expired' => $query->whereNull('notified_at')->where('expires_at', '<=', now()),
                        default => $query,
                    }),
                SelectFilter::make('channel')
                    ->label(__('back_in_stock.admin.columns.channel'))
                    ->options(fn (): array => collect(StockSubscriptionChannel::cases())->mapWithKeys(fn (StockSubscriptionChannel $case): array => [$case->value => $case->label()])->all()),
            ])
            ->recordActions([
                DeleteAction::make()->modalDescription(__('help_actions.catalog.stock_subscription_delete'))->after(fn (StockSubscription $record) => app(StockSubscriptionAdminService::class)->recordDeletion(1, $record->product_id)),
                Action::make('delete_recipient')
                    ->label(__('back_in_stock.admin.actions.delete_recipient'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('back_in_stock.admin.actions.delete_recipient_confirm'))
                    ->authorize(fn (StockSubscription $record): bool => Gate::allows('delete', $record))
                    ->action(function (StockSubscription $record): void {
                        $count = app(StockSubscriptionAdminService::class)->deleteRecipient($record);

                        Notification::make()->success()->title(__('back_in_stock.admin.deleted', ['count' => $count]))->send();
                    }),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()->modalDescription(__('help_actions.catalog.stock_subscription_delete_many'))->after(fn (Collection $records) => app(StockSubscriptionAdminService::class)->recordDeletion($records->count())),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockSubscriptions::route('/'),
        ];
    }

    private static function state(StockSubscription $record): string
    {
        return match (true) {
            $record->failed_at !== null => 'failed',
            $record->notified_at !== null => 'notified',
            $record->expires_at->isFuture() => 'waiting',
            default => 'expired',
        };
    }

    private static function recipient(StockSubscription $record): string
    {
        $full = Gate::allows('viewAny', Customer::class);
        $email = $record->email ?? $record->customer?->email;

        if ($email !== null) {
            return $full ? $email : PiiMask::email($email);
        }

        $username = $record->telegramAccount?->username;

        return $full && $username !== null ? '@'.$username : StockSubscriptionChannel::Telegram->label();
    }
}
