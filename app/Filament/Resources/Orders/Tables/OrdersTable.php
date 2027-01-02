<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Tables;

use App\Enums\OrderChannel;
use App\Enums\OrderQuickFilter;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ReturnState;
use App\Enums\ShipmentProblem;
use App\Enums\TagKind;
use App\Exceptions\SalesException;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\TagControls;
use App\Models\CreditAccount;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Models\User;
use App\Services\Analytics\SourceOptions;
use App\Services\Analytics\TrafficSource;
use App\Services\B2b\Credit\CreditService;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Orders\OrderQuery;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\StaffOptions;
use App\Services\Search\SearchNormalizer;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Carbon\Carbon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Request list (OR-01, OR-02). All conditions go through {@see OrderQuery}, the same code the export uses.
 */
final class OrdersTable
{
    /** A reservation with fewer hours left is shown in red (OR-01). */
    public const URGENT_HOURS = 6;

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label(__('admin_orders.table.number'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    // MR-12: «связан с Z-00045» next to the number.
                    ->description(fn (Order $record): ?string => $record->relatedOrder === null ? null : __('admin_orders.table.related', ['number' => $record->relatedOrder->number])),
                TextColumn::make('type')
                    ->label(__('admin_orders.table.type'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (OrderType|string $state): string => ($state instanceof OrderType ? $state : OrderType::from($state))->label()),
                // TM-14: where the request came from; can be hidden with the column switch.
                TextColumn::make('channel')
                    ->label(__('pwa.admin.channel'))
                    ->badge()
                    ->color(fn (OrderChannel|string $state): string => ($state instanceof OrderChannel ? $state : OrderChannel::from($state))->color())
                    ->formatStateUsing(fn (OrderChannel|string $state): string => ($state instanceof OrderChannel ? $state : OrderChannel::from($state))->label())
                    ->toggleable(),
                // AN-18: source / medium, the campaign in the tooltip; switched on in the column settings.
                TextColumn::make('source')
                    ->label(__('analytics.source.column'))
                    ->state(fn (Order $record): string => TrafficSource::describe($record))
                    ->tooltip(fn (Order $record): ?string => $record->utm_campaign === null ? null : __('analytics.source.campaign_tooltip', ['campaign' => $record->utm_campaign]))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('admin_orders.table.status'))
                    ->badge()
                    ->color(fn (OrderStatus|string $state): string => ($state instanceof OrderStatus ? $state : OrderStatus::from($state))->color())
                    ->formatStateUsing(fn (OrderStatus|string $state, Order $record): string => ($state instanceof OrderStatus ? $state : OrderStatus::from($state))->label($record->type)),
                // RT-07: a column of the order, so no query of its own.
                TextColumn::make('return_state')
                    ->label(__('returns.fields.return_state'))
                    ->badge()
                    ->color('warning')
                    ->state(fn (Order $record): ?ReturnState => $record->return_state === ReturnState::None ? null : $record->return_state)
                    ->formatStateUsing(fn (ReturnState $state): string => $state->label())
                    ->placeholder('—')
                    ->toggleable()
                    ->visible(fn (): bool => app(WarehouseSettings::class)->returns_enabled),
                TextColumn::make('customer_name')
                    ->label(__('admin_orders.table.customer')),
                TextColumn::make('customer_phone')
                    ->label(__('admin_orders.table.phone'))
                    ->url(fn (Order $record): string => 'tel:'.$record->customer_phone)
                    ->color('gray'),
                IconColumn::make('phone_verified')
                    ->label(__('phone_verification.badge'))
                    ->tooltip(__('phone_verification.badge'))
                    ->boolean(),
                // DL-11, PP-10: what a manager still has to look at in the delivery.
                TextColumn::make('delivery.price_confirmed')
                    ->label(__('delivery.order.price_column'))
                    ->badge()
                    ->color('warning')
                    ->state(fn (Order $record): ?string => $record->delivery?->price_confirmed === false ? __('delivery.order.unconfirmed') : null)
                    // The same condition as the filter «Цена доставки не подтверждена».
                    ->visible(fn (): bool => app(DeliveryFeatures::class)->addressPriced()),
                TextColumn::make('delivery.pickup_point_gone_at')
                    ->label(__('delivery.order.point'))
                    ->badge()
                    ->color('danger')
                    ->state(fn (Order $record): ?string => $record->delivery?->pickup_point_gone_at !== null ? __('delivery.pickup.gone') : null)
                    ->visible(fn (): bool => app(DeliveryFeatures::class)->pickup()),
                TextColumn::make('problemShipment.problem')
                    ->label(__('shipments.fields.problem'))
                    ->badge()
                    ->color('danger')
                    ->formatStateUsing(fn (ShipmentProblem $state): string => $state->label())
                    ->placeholder('—')
                    ->visible(fn (): bool => self::followsShipments()),
                TextColumn::make('total')
                    ->label(__('admin_orders.table.total'))
                    ->sortable()
                    ->alignEnd()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : Money::format(Money::fromRubles($state))),
                // PS-06: hideable, shown by default while payment marks are on.
                TextColumn::make('payment_status')
                    ->label(__('payments.column'))
                    ->badge()
                    ->color(fn (PaymentStatus $state): string => $state->color())
                    ->state(fn (Order $record): ?PaymentStatus => $record->type === OrderType::Inquiry ? null : $record->payment_status)
                    ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                    ->placeholder('—')
                    ->toggleable()
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->payments_enabled),
                // TR-07: hidden by default.
                TextColumn::make('tracking_number')
                    ->label(__('order_desk.tracking.column'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->tracking_enabled),
                // RP-12: hidden by default, only with the responsible manager interface.
                TextColumn::make('manager.name')
                    ->label(__('order_desk.manager.column'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->manager_field_enabled),
                // CO-09: once companies were switched on.
                TextColumn::make('company')
                    ->label(__('b2b.companies.admin.column'))
                    ->state(fn (Order $record): ?string => $record->companyName())
                    ->placeholder('—')
                    ->toggleable()
                    ->visible(fn (): bool => app(B2bSettings::class)->companies_seen),
                // AR-02: only while tags are on.
                TagControls::column(),
                TextColumn::make('items_count')
                    ->label(__('admin_orders.table.items'))
                    ->counts('items')
                    ->alignCenter(),
                // CR-08: only while deferred payment is on.
                TextColumn::make('payment_due_at')
                    ->label(__('b2b.credit.due'))
                    ->date('d.m.Y')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable()
                    ->visible(fn (): bool => app(CreditService::class)->enabled()),
                TextColumn::make('created_at')
                    ->label(__('admin_orders.table.created_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('reserved_until')
                    ->label(__('admin_orders.table.reserved_until'))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->color(fn (Order $record): ?string => self::isUrgent($record) ? 'danger' : null),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'relatedOrder:id,number,type', 'promoLink:id,name',
                ...(app(OrderDeskSettings::class)->manager_field_enabled ? ['manager:id,name'] : []),
                ...(TagControls::enabled() ? ['tags'] : []),
            ]))
            ->searchUsing(fn (Builder $query, string $search) => OrderQuery::search($query, $search))
            // Twenty-odd filters: two columns in a wider window with its own scroll instead of a page-long list.
            ->filtersFormColumns(['default' => 1, 'sm' => 2])
            ->filtersFormWidth(Width::TwoExtraLarge)
            ->filtersFormMaxHeight('70vh')
            ->filters([
                SelectFilter::make('type')
                    ->label(__('admin_orders.filters.type'))
                    ->options(OrderType::options())
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['type' => $data['value'] ?? null])),
                SelectFilter::make('status')
                    ->label(__('admin_orders.filters.status'))
                    ->options(OrderStatus::options())
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['status' => $data['value'] ?? null])),
                SelectFilter::make('payment_status')
                    ->label(__('payments.filter'))
                    ->multiple()
                    ->options(PaymentStatus::options())
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->payments_enabled)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['payment_status' => $data['values'] ?? null])),
                SelectFilter::make('return_state')
                    ->label(__('returns.filters.order'))
                    ->options(ReturnState::options())
                    ->visible(fn (): bool => app(WarehouseSettings::class)->returns_enabled)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['return_state' => self::returnState($data['value'] ?? null)])),
                SelectFilter::make('has_tracking')
                    ->label(__('order_desk.tracking.filter'))
                    ->options(['yes' => __('order_desk.tracking.filter_yes'), 'no' => __('order_desk.tracking.filter_no')])
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->tracking_enabled)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['has_tracking' => $data['value'] ?? null])),
                SelectFilter::make('manager')
                    ->label(__('order_desk.manager.filter'))
                    ->options(fn (): array => [StaffOptions::MINE => __('order_desk.manager.mine')] + StaffOptions::all())
                    ->visible(fn (): bool => app(OrderDeskSettings::class)->manager_field_enabled)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['manager_id' => self::managerId($data['value'] ?? null)])),
                // RP-19: the conditions of the ready-made views.
                SelectFilter::make('quick')
                    ->label(__('table_views.quick.label'))
                    ->options(fn (): array => OrderQuickFilter::options(app(OrderDeskSettings::class)))
                    ->visible(fn (): bool => OrderQuickFilter::options(app(OrderDeskSettings::class)) !== [])
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['quick' => self::quick($data['value'] ?? null)])),
                TernaryFilter::make('phone_verified')
                    ->label(__('phone_verification.badge'))
                    ->placeholder(__('customers.filters.all'))
                    ->trueLabel(__('customers.filters.yes'))
                    ->falseLabel(__('customers.filters.no'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('phone_verified', true),
                        false: fn (Builder $query): Builder => $query->where('phone_verified', false),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                SelectFilter::make('channel')
                    ->label(__('pwa.admin.channel'))
                    ->options(fn (): array => OrderChannel::options(app(OrderDeskSettings::class)->manual_order_enabled))
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['channel' => self::channel($data['value'] ?? null)])),
                SelectFilter::make('source')
                    ->label(__('analytics.source.column'))
                    ->options(fn (): array => app(SourceOptions::class)->all())
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['source' => $data['value'] ?? null])),
                Filter::make('campaign')
                    ->schema([TextInput::make('campaign')->label(__('analytics.source.campaign'))->maxLength(100)])
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['campaign' => $data['campaign'] ?? null]))
                    ->indicateUsing(fn (array $data): array => filled($data['campaign'] ?? null)
                        ? [__('analytics.source.campaign_tooltip', ['campaign' => $data['campaign']])]
                        : []),
                Filter::make('period')
                    ->label(__('admin_orders.filters.period'))
                    ->schema([
                        DatePicker::make('created_from')->label(__('admin_orders.filters.created_from')),
                        DatePicker::make('created_until')->label(__('admin_orders.filters.created_until')),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, [
                        'created_from' => $data['created_from'] ?? null,
                        'created_until' => $data['created_until'] ?? null,
                    ]))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['created_from'] ?? null)) {
                            $indicators[] = __('admin_orders.filters.indicator_from', ['date' => Carbon::parse($data['created_from'])->format('d.m.Y')]);
                        }

                        if (filled($data['created_until'] ?? null)) {
                            $indicators[] = __('admin_orders.filters.indicator_until', ['date' => Carbon::parse($data['created_until'])->format('d.m.Y')]);
                        }

                        return $indicators;
                    }),
                Filter::make('reserved_via_cart')
                    ->label(__('admin_orders.filters.reserved_via_cart'))
                    ->toggle()
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['reserved_via_cart' => (bool) ($data['isActive'] ?? false)])),
                // DL-11: a zones order the manager still has to price.
                Filter::make('delivery_unconfirmed')
                    ->label(__('delivery.order.unconfirmed'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('delivery', fn (Builder $delivery): Builder => $delivery->where('price_confirmed', false)))
                    ->visible(fn (): bool => app(DeliveryFeatures::class)->addressPriced()),
                // PP-10: the pickup point of an order closed.
                Filter::make('pickup_point_gone')
                    ->label(__('delivery.pickup.gone'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('delivery', fn (Builder $delivery): Builder => $delivery->whereNotNull('pickup_point_gone_at')))
                    ->visible(fn (): bool => app(DeliveryFeatures::class)->pickup()),
                // TK-10.
                Filter::make('delivery_problems')
                    ->label(__('shipments.problems_filter'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('problemShipment'))
                    ->visible(fn (): bool => self::followsShipments()),
                TagControls::filter(TagKind::Order)
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['tag_ids' => self::tagIds($data['values'] ?? null)])),
                SelectFilter::make('company')
                    ->label(__('b2b.companies.admin.column'))
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search): array {
                        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';

                        return CustomerCompany::query()->whereRaw("name like ? escape '!'", [$like])
                            ->orderBy('name')->orderBy('id')->limit(50)->pluck('name', 'id')->all();
                    })
                    ->getOptionLabelUsing(fn ($value): ?string => CustomerCompany::query()->whereKey((int) $value)->value('name'))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('orders.customer_company_id', (int) $data['value']) : $query)
                    // Company names are for `companies.view` (the policy also asks that companies were switched on).
                    ->visible(fn (): bool => app(B2bSettings::class)->companies_seen && Gate::allows('viewAny', CustomerCompany::class)),
                Filter::make('credit')
                    ->label(__('b2b.credit.filter'))
                    ->toggle()
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['credit' => (bool) ($data['isActive'] ?? false)]))
                    ->visible(fn (): bool => app(CreditService::class)->enabled()),
                Filter::make('credit_overdue')
                    ->label(__('b2b.credit.filter_overdue'))
                    ->toggle()
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['credit_overdue' => (bool) ($data['isActive'] ?? false)]))
                    ->visible(fn (): bool => app(CreditService::class)->enabled()),
                // CR-08: the link «Заказы» of the list «Задолженность».
                SelectFilter::make('credit_account')
                    ->label(__('b2b.credit.filter_account'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::creditAccountOptions($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        $account = CreditAccount::query()->with(['customer:id,name', 'company:id,name'])->find((int) $value);

                        return $account === null ? null : self::creditAccountLabel($account);
                    })
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['credit_account_id' => $data['value'] ?? null]))
                    // NF-174: the accounts are for `credit.view`; a hidden filter is not applied.
                    ->visible(fn (): bool => self::showsCreditAccounts()),
                SelectFilter::make('delivery_method')
                    ->label(__('admin_orders.filters.delivery'))
                    ->options(fn (): array => Order::query()
                        ->whereNotNull('delivery_method')
                        ->distinct()
                        ->orderBy('delivery_method')
                        ->pluck('delivery_method', 'delivery_method')
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => OrderQuery::apply($query, ['delivery_method' => $data['value'] ?? null])),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    TagControls::bulkAction(TagKind::Order),
                    // D-051: deletion goes through the service so active requests give their stock back.
                    DeleteBulkAction::make()
                        // PS-05: warns when paid requests are among the selected ones.
                        ->modalDescription(function (Collection $records): string {
                            $paid = 0;

                            foreach ($records as $record) {
                                $paid += $record instanceof Order ? PaymentSummary::of($record)->paid : 0;
                            }

                            $warning = app(OrderDeskSettings::class)->payments_enabled && $paid > 0
                                ? __('payments.warning_bulk', ['amount' => Money::format($paid)])
                                : '';

                            return trim($warning.' '.__('help_actions.orders.delete_many'));
                        })
                        ->using(function (DeleteBulkAction $action, iterable $records): void {
                            $actor = Auth::user();
                            $isFirst = true;

                            foreach ($records as $record) {
                                try {
                                    app(OrderService::class)->delete($record, $actor instanceof User ? $actor : null);
                                } catch (SalesException $e) {
                                    // RT-21: an expected refusal (a posted return): the reason is shown, nothing is logged.
                                    $reason = $e->getMessage();
                                    $action->reportBulkProcessingFailure($reason, fn (int $count): string => __('admin_orders.actions.delete_refused', ['count' => $count, 'reason' => $reason]));
                                } catch (Throwable $e) {
                                    $action->reportBulkProcessingFailure();

                                    if ($isFirst) {
                                        report($e);
                                        $isFirst = false;
                                    }
                                }
                            }
                        }),
                ]),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('orders.created_at')->orderByDesc('orders.id'))
            ->recordUrl(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('admin_orders.table.empty_heading'));
    }

    /** «Мои» means the signed-in staff member; the export gets the id, because it may run in the queue. */
    public static function managerId(mixed $value): ?int
    {
        // The filter state comes from the client: it may be anything.
        if (! is_scalar($value)) {
            return null;
        }

        if ($value === StaffOptions::MINE) {
            return (int) Auth::id();
        }

        return ctype_digit((string) $value) ? (int) $value : null;
    }

    /**
     * AR-02: applied only while tags are on.
     *
     * @return list<int>|null
     */
    public static function tagIds(mixed $value): ?array
    {
        $ids = is_array($value) ? array_values(array_filter(array_map(intval(...), array_filter($value, 'is_scalar')))) : [];

        return $ids === [] || ! TagControls::enabled() ? null : $ids;
    }

    /** «Вручную» is not applied while manual orders are off (RP-20). */
    public static function channel(mixed $value): ?string
    {
        $channel = is_scalar($value) ? OrderChannel::tryFrom((string) $value) : null;

        return $channel === null || ($channel === OrderChannel::Manual && ! app(OrderDeskSettings::class)->manual_order_enabled)
            ? null
            : $channel->value;
    }

    public static function showsCreditAccounts(): bool
    {
        return app(CreditService::class)->enabled() && app(PermissionService::class)->allowsCurrent('credit.view');
    }

    /**
     * @return array<int, string> at most 50 accounts found by the owner's name (a company only for `companies.view`) or number
     */
    private static function creditAccountOptions(string $search): array
    {
        if (! self::showsCreditAccounts()) {
            return [];
        }

        $like = '%'.app(SearchNormalizer::class)->escapeLike($search).'%';
        $companies = Gate::allows('viewAny', CustomerCompany::class);
        $byName = fn (Builder $owner): Builder => $owner->whereRaw("name like ? escape '!'", [$like]);

        return CreditAccount::query()->with(['customer:id,name', 'company:id,name'])
            ->where(function (Builder $query) use ($search, $companies, $byName): void {
                $query->whereHas('customer', $byName);

                if ($companies) {
                    $query->orWhereHas('company', $byName);
                }

                if (ctype_digit($search)) {
                    $query->orWhere('id', (int) $search);
                }
            })
            ->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (CreditAccount $account): array => [$account->id => self::creditAccountLabel($account)])->all();
    }

    private static function creditAccountLabel(CreditAccount $account): string
    {
        if ($account->customer_company_id === null) {
            return $account->customer->name ?? '#'.$account->id;
        }

        return Gate::allows('viewAny', CustomerCompany::class)
            ? (string) ($account->company->name ?? '#'.$account->id)
            : __('b2b.credit.filter_company', ['id' => $account->id]);
    }

    /** RT-21: applied only while returns are on (RP-20). */
    public static function returnState(mixed $value): ?string
    {
        return is_scalar($value) && app(WarehouseSettings::class)->returns_enabled ? ReturnState::tryFrom((string) $value)?->value : null;
    }

    /** A condition of a switched-off feature is not applied (RP-20). */
    public static function quick(mixed $value): ?string
    {
        $filter = is_scalar($value) ? OrderQuickFilter::tryFrom((string) $value) : null;

        return $filter !== null && $filter->isAvailable(app(OrderDeskSettings::class)) ? $filter->value : null;
    }

    public static function isUrgent(Order $order): bool
    {
        return $order->reserved_until !== null
            && in_array($order->status, [OrderStatus::New, OrderStatus::Reserved], true)
            && $order->reserved_until->lt(now()->addHours(self::URGENT_HOURS));
    }

    private static function followsShipments(): bool
    {
        $features = app(DeliveryFeatures::class);

        return $features->shipments() || $features->tracking();
    }
}
