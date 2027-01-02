<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\AdminTable;
use App\Enums\ExportType;
use App\Enums\OrderType;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Concerns\HasSavedViews;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Models\Order;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\NewRequestsCounter;
use App\Services\Orders\OrderQuery;
use App\Settings\OrderDeskSettings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-import-type Params from OrderQuery
 */
class ListOrders extends ListRecords
{
    use HasPageHelp;
    use HasSavedViews;

    protected static string $resource = OrderResource::class;

    public static function helpPageId(): string
    {
        return 'list_orders';
    }

    /**
     * Tabs «Все / Заказы / Резервы / Заявки» with the count of new requests in each (OR-01).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = app(NewRequestsCounter::class)->byType();

        $tabs = [
            'all' => Tab::make(__('admin_orders.tabs.all'))
                ->badge(array_sum($counts) ?: null)
                ->badgeColor('warning')
                ->badgeTooltip(__('admin_orders.tabs.new_badge')),
        ];

        foreach (OrderType::cases() as $type) {
            $tabs[$type->value] = Tab::make($type->pluralLabel())
                ->badge($counts[$type->value] ?: null)
                ->badgeColor('warning')
                ->badgeTooltip(__('admin_orders.tabs.new_badge'))
                ->modifyQueryUsing(fn (Builder $query): Builder => OrderQuery::apply($query, ['tab' => $type->value]));
        }

        return $tabs;
    }

    /** The filter values of the address are there before the table is built. */
    public function mount(): void
    {
        parent::mount();

        $this->dropMalformedFilterValues();
    }

    /** Runs after every property a client has changed. */
    public function updated(string $property): void
    {
        if (str_starts_with($property, 'tableFilters') || str_starts_with($property, 'tableDeferredFilters')) {
            $this->dropMalformedFilterValues();
        }
    }

    /**
     * A filter value is a scalar, or a list of scalars under `values`. A request may send anything: what has another
     * shape is dropped here, before the table reads it (Filament itself fails on an array where it expects a value).
     */
    private function dropMalformedFilterValues(): void
    {
        foreach (['tableFilters', 'tableDeferredFilters'] as $property) {
            foreach ($this->{$property} ?? [] as $name => $fields) {
                if (! is_array($fields)) {
                    unset($this->{$property}[$name]);

                    continue;
                }

                foreach ($fields as $field => $value) {
                    if ($field === 'values') {
                        $this->{$property}[$name][$field] = array_values(array_filter((array) $value, is_scalar(...)));
                    } elseif ($value !== null && ! is_scalar($value)) {
                        $this->{$property}[$name][$field] = null;
                    }
                }
            }
        }
    }

    public function savedViewsTable(): AdminTable
    {
        return AdminTable::Orders;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->emptyStateActions([$this->createOrderAction()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->savedViewActions(),
            // DO-01: only while «Заказ вручную» is on and the permission is held.
            $this->createOrderAction(),
            Action::make('export_excel')
                ->label(__('admin_orders.actions.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->modalHeading(__('admin_orders.actions.export_heading'))
                ->modalDescription(__('admin_orders.actions.export_description'))
                ->visible(fn (): bool => Gate::allows('export', Order::class))
                ->action(function (): void {
                    abort_unless(Gate::allows('export', Order::class), 403);

                    $params = $this->exportParams();

                    if (app(OrdersExporter::class)->count($params) === 0) {
                        Notification::make()->warning()
                            ->title(__('admin_orders.actions.export_empty'))
                            ->body(__('admin_orders.actions.export_empty_body'))
                            ->send();

                        return;
                    }

                    $user = Auth::user();

                    ListExports::start($params, $user instanceof User ? $user : null, ExportType::Orders);
                }),
        ];
    }

    /**
     * The current tab, table filters and search as a serializable array (EX-02).
     *
     * @return Params
     */
    public function exportParams(): array
    {
        $period = $this->getTableFilterState('period') ?? [];

        return array_filter([
            'tab' => $this->activeTab !== 'all' ? $this->activeTab : null,
            'type' => $this->getTableFilterState('type')['value'] ?? null,
            'status' => $this->getTableFilterState('status')['value'] ?? null,
            'created_from' => $period['created_from'] ?? null,
            'created_until' => $period['created_until'] ?? null,
            'delivery_method' => $this->getTableFilterState('delivery_method')['value'] ?? null,
            // RP-23: the export holds what the list shows, so a view exports its rows.
            'channel' => OrdersTable::channel($this->getTableFilterState('channel')['value'] ?? null),
            'reserved_via_cart' => ($this->getTableFilterState('reserved_via_cart')['isActive'] ?? false) ? true : null,
            'phone_verified' => $this->getTableFilterState('phone_verified')['value'] ?? null,
            'source' => $this->getTableFilterState('source')['value'] ?? null,
            'campaign' => $this->getTableFilterState('campaign')['campaign'] ?? null,
            'payment_status' => app(OrderDeskSettings::class)->payments_enabled ? array_values((array) ($this->getTableFilterState('payment_status')['values'] ?? [])) : null,
            'has_tracking' => app(OrderDeskSettings::class)->tracking_enabled ? ($this->getTableFilterState('has_tracking')['value'] ?? null) : null,
            'manager_id' => app(OrderDeskSettings::class)->manager_field_enabled
                ? OrdersTable::managerId($this->getTableFilterState('manager')['value'] ?? null)
                : null,
            'return_state' => OrdersTable::returnState($this->getTableFilterState('return_state')['value'] ?? null),
            'quick' => OrdersTable::quick($this->getTableFilterState('quick')['value'] ?? null),
            'tag_ids' => OrdersTable::tagIds($this->getTableFilterState('tags')['values'] ?? null),
            ...(app(CreditService::class)->enabled() ? [
                'credit' => ($this->getTableFilterState('credit')['isActive'] ?? false) ? true : null,
                'credit_overdue' => ($this->getTableFilterState('credit_overdue')['isActive'] ?? false) ? true : null,
                'credit_account_id' => OrdersTable::showsCreditAccounts() ? ($this->getTableFilterState('credit_account')['value'] ?? null) : null,
            ] : []),
            'search' => filled($this->tableSearch) ? trim((string) $this->tableSearch) : null,
        ], fn (mixed $value): bool => filled($value));
    }

    /** HN-12: the first action of the list, offered in the header and on the empty table. */
    private function createOrderAction(): Action
    {
        return Action::make('create_order')
            ->label(__('order_desk.manual.button'))
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => Gate::allows('create', Order::class))
            ->url(fn (): string => OrderResource::getUrl('create'));
    }
}
