<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\AuditAction;
use App\Enums\ExportType;
use App\Enums\OrderChannel;
use App\Enums\PaymentStatus;
use App\Enums\ReportDimension;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\RecalculateReportDays;
use App\Models\User;
use App\Services\Catalog\CategoryTree;
use App\Services\Pricing\ContractPrices;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * «Отчёты» (RP-01, RP-09…RP-13). Reads the daily aggregates only. Cost and margin figures are computed and sent to the
 * browser only with `reports.margin`; the right is checked on every request, never stored in the component.
 *
 * @phpstan-import-type Row from SalesReportQuery
 */
class SalesReports extends Page
{
    public const TABS = ['overview', 'products', 'categories', 'channels', 'sources', 'groups', 'promo', 'managers', 'payments', 'customers', 'price_sources', 'returns'];

    private const BREAKDOWNS = [
        'channels' => ReportDimension::Channel,
        'sources' => ReportDimension::Source,
        'groups' => ReportDimension::Group,
        'promo' => ReportDimension::Promo,
        'managers' => ReportDimension::Manager,
        'payments' => ReportDimension::Payment,
        'price_sources' => ReportDimension::PriceSource,
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'sales-reports';

    protected string $view = 'filament.pages.sales-reports';

    #[Url]
    public string $period = '30d';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    #[Url]
    public ?string $granularity = null;

    #[Url]
    public bool $compare = false;

    #[Url]
    public string $tab = 'overview';

    #[Url]
    public string $sort = 'revenue';

    #[Url]
    public bool $collapse = false;

    #[Url]
    public ?string $category = null;

    public static function canAccess(): bool
    {
        return app(OrderDeskSettings::class)->reports_enabled && app(PermissionService::class)->allowsCurrent('reports.view');
    }

    /** Every Livewire request, not only the first one, needs the right (NF-82). */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('reports.title');
    }

    public function getTitle(): string
    {
        return __('reports.title');
    }

    public function canMargin(): bool
    {
        return app(PermissionService::class)->allowsCurrent('reports.margin');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label(__('reports.actions.refresh'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(fn () => $this->refreshToday()),
            Action::make('export')
                ->label(__('reports.actions.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('reports.export'))
                ->action(function (): void {
                    abort_unless(app(PermissionService::class)->allowsCurrent('reports.export'), 403);
                    $period = $this->reportPeriod();
                    $user = auth()->user();

                    ListExports::start([
                        'from' => $period->first(),
                        'to' => $period->last(),
                        'granularity' => $period->granularity($this->granularity),
                        'compare' => $this->compare,
                    ], $user instanceof User ? $user : null, ExportType::SalesReport);
                }),
        ];
    }

    /** RP-03: offered with the warning about a changed time zone. */
    public function rebuildAction(): Action
    {
        return Action::make('rebuild')
            ->label(__('reports.actions.rebuild'))
            ->requiresConfirmation()
            ->visible(fn (): bool => app(PermissionService::class)->allowsCurrent('settings.order_desk.update'))
            ->action(function (): void {
                abort_unless(app(PermissionService::class)->allowsCurrent('settings.order_desk.update'), 403);
                app(AuditLogger::class)->record(AuditAction::ReportsRebuildRequested);
                app(ReportDirtyDays::class)->rebuild();
                Notification::make()->success()->title(__('reports.notifications.rebuild_queued'))->send();
            });
    }

    /** RP-08: «Обновить», at most once a minute per staff member. */
    public function refreshToday(): void
    {
        $done = RateLimiter::attempt('reports-refresh:'.auth()->id(), 1, function (): void {
            app(ReportDirtyDays::class)->refresh(CarbonImmutable::now()->format('Y-m-d'));
            RecalculateReportDays::dispatch();
        }, 60);

        Notification::make()
            ->{$done === false ? 'warning' : 'success'}()
            ->title(__($done === false ? 'reports.notifications.too_often' : 'reports.notifications.refresh_queued'))
            ->send();
    }

    public function reportPeriod(): ReportPeriod
    {
        return ReportPeriod::make($this->period, $this->from, $this->to);
    }

    public function updatedPeriod(): void
    {
        if ($this->period === 'custom') {
            $period = ReportPeriod::make('30d');
            $this->from ??= $period->first();
            $this->to ??= $period->last();
        } else {
            $this->from = $this->to = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = app(SalesReportQuery::class);
        $settings = app(OrderDeskSettings::class);
        $period = $this->reportPeriod();
        $margin = $this->canMargin();
        // RT-16: the returns tiles, columns and tab exist once a return was posted.
        $returns = app(WarehouseSettings::class)->returns_used_at !== null;
        $tabs = array_values(array_filter(self::TABS, fn (string $tab): bool => match ($tab) {
            'payments' => $settings->payments_enabled,
            'returns' => $returns,
            // CP-10: the cut of contract prices while they are on.
            'price_sources' => app(ContractPrices::class)->enabled(),
            default => true,
        }));
        $tab = in_array($this->tab, $tabs, true) ? $this->tab : 'overview';
        $sort = in_array($this->sort, ['qty', 'revenue'], true) || ($margin && $this->sort === 'margin') ? $this->sort : 'revenue';

        $data = [
            'activeTab' => $tab,
            'tabs' => $tabs,
            'margin' => $margin,
            'returns' => $returns,
            'sortBy' => $sort,
            'range' => $period,
            'grain' => $period->granularity($this->granularity),
            'state' => $query->state($period),
            'zone' => $settings->reports_timezone !== null && $settings->reports_timezone !== config('app.timezone') ? $settings->reports_timezone : null,
            'totals' => $query->totals($period),
            'previous' => $this->compare ? $query->totals($period->previous()) : null,
            'canOrders' => app(PermissionService::class)->allowsCurrent('orders.view'),
            'canProducts' => app(PermissionService::class)->allowsCurrent('products.view'),
        ];

        if ($tab === 'products') {
            $tree = app(CategoryTree::class);
            $category = (int) $this->category;
            $data['categoryOptions'] = $tree->indentedOptions();
            $data['products'] = $query->products($period, $sort, $this->collapse, $category > 0 ? [$category, ...$tree->descendantIds($category)] : null);
        } elseif ($tab === 'categories') {
            $data['categories'] = $query->categories($period);
        } elseif (isset(self::BREAKDOWNS[$tab])) {
            $rows = $query->rows(self::BREAKDOWNS[$tab], $period);
            $data['rows'] = $query->limit($this->sortRows($rows, $sort, $margin));
            $data['campaigns'] = $tab === 'sources' ? $query->campaignsBySource($period) : [];
        } elseif ($tab === 'returns') {
            $data['rows'] = $query->rows(ReportDimension::ReturnReason, $period);
            $data['returned'] = $query->returnedProducts($period);
        } elseif ($tab === 'customers') {
            $data['rows'] = $query->rows(ReportDimension::CustomerKind, $period);
            $data['series'] = $query->series($period, $data['grain'], ReportDimension::CustomerKind);
        }

        return $data;
    }

    /**
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function sortRows(array $rows, string $sort, bool $margin): array
    {
        $value = match (true) {
            $sort === 'qty' => fn (array $row): int => $row['metrics']['orders'],
            $sort === 'margin' && $margin => fn (array $row): int => $row['metrics']['costed'] - $row['metrics']['cost'],
            default => fn (array $row): int => $row['metrics']['revenue'],
        };

        usort($rows, fn (array $a, array $b): int => $value($b) <=> $value($a));

        return $rows;
    }

    /**
     * RP-11: the request list with the same condition and period, only when the list offers that filter right now
     * (RP-20).
     */
    public function ordersUrl(string $tab, string $key): ?string
    {
        $desk = app(OrderDeskSettings::class);
        $source = $tab === 'sources' ? (SalesReportQuery::utm($key)['source'] ?? '') : '';

        $filters = match (true) {
            $tab === 'channels' && ($key !== OrderChannel::Manual->value || $desk->manual_order_enabled) => ['channel' => ['value' => $key]],
            $source !== '' => ['source' => ['value' => $source]],
            $tab === 'managers' && $desk->manager_field_enabled && ctype_digit($key) => ['manager' => ['value' => $key]],
            $tab === 'payments' && $desk->payments_enabled && PaymentStatus::tryFrom($key) !== null => ['payment_status' => ['values' => [$key]]],
            default => null,
        };

        if ($filters === null) {
            return null;
        }

        $period = $this->reportPeriod();

        // The list reads these from the query string under `tab` and `filters`.
        return OrderResource::getUrl('index', [
            'tab' => 'all',
            'filters' => $filters + ['period' => ['created_from' => $period->first(), 'created_until' => $period->last()]],
        ]);
    }

    public function productUrl(int $id): string
    {
        return ProductResource::getUrl('edit', ['record' => $id]);
    }
}
