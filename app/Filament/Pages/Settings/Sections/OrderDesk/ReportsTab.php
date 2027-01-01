<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\OrderDesk;

use App\Enums\AuditAction;
use App\Enums\ReportSaleMode;
use App\Filament\Support\FeatureStatus;
use App\Jobs\AssignOrderManagers;
use App\Jobs\BackfillOrderItemCosts;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesReportQuery;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;

/**
 * «Отчёты» (RP-01, RP-02, RP-15) with the maintenance actions of RP-05, RP-08 and RP-12.
 */
final class ReportsTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('reports')
            ->label(__('order_desk.tabs.reports'))
            ->hidden(! self::isLive())
            ->schema([
                FeatureStatus::make('reports'),
                Toggle::make('reports_enabled')->label(__('order_desk.fields.reports_enabled'))->helperText(__('order_desk.hints.reports_enabled')),
                Select::make('report_sale_mode')
                    ->label(__('order_desk.fields.report_sale_mode'))
                    ->helperText(__('order_desk.hints.report_sale_mode'))
                    ->options(ReportSaleMode::options())
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('reports_dashboard')->label(__('order_desk.fields.reports_dashboard')),
                Text::make(fn (): string => self::progress())->visible(fn (): bool => self::progress() !== ''),
                Actions::make([
                    Action::make('rebuildReports')
                        ->label(__('reports.actions.rebuild'))
                        ->color('gray')
                        ->requiresConfirmation()
                        ->visible(fn (): bool => app(OrderDeskSettings::class)->reports_enabled && self::allows('settings.order_desk.update'))
                        ->action(function (): void {
                            abort_unless(self::allows('settings.order_desk.update'), 403);
                            app(AuditLogger::class)->record(AuditAction::ReportsRebuildRequested);
                            app(ReportDirtyDays::class)->rebuild();
                            self::done('reports.notifications.rebuild_queued');
                        }),
                    Action::make('backfillCosts')
                        ->label(__('reports.actions.backfill_costs'))
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalDescription(__('reports.actions.backfill_costs_warning'))
                        ->visible(fn (): bool => self::allows('settings.order_desk.update') && self::allows('reports.margin'))
                        ->action(function (): void {
                            abort_unless(self::allows('settings.order_desk.update') && self::allows('reports.margin'), 403);
                            app(AuditLogger::class)->record(AuditAction::OrderCostsBackfillRequested);
                            BackfillOrderItemCosts::dispatch();
                            self::done('reports.notifications.backfill_queued');
                        }),
                    Action::make('assignManagers')
                        ->label(__('reports.actions.assign_managers'))
                        ->color('gray')
                        ->requiresConfirmation()
                        ->visible(fn (): bool => self::allows('settings.order_desk.update'))
                        ->action(function (): void {
                            abort_unless(self::allows('settings.order_desk.update'), 403);
                            app(AuditLogger::class)->record(AuditAction::OrderManagersAssignRequested);
                            AssignOrderManagers::dispatch();
                            self::done('reports.notifications.assign_queued');
                        }),
                ])->key('reportActions'),
            ]);
    }

    /** RP-08: «Пересчитано N из M дней» while a full recalculation runs, else ''. */
    private static function progress(): string
    {
        if (! app(OrderDeskSettings::class)->reports_enabled) {
            return '';
        }

        $state = app(SalesReportQuery::class)->state(ReportPeriod::make('today'));

        return $state['pending'] > 1
            ? __('reports.state.progress', ['done' => $state['total'] - $state['pending'], 'total' => $state['total']])
            : '';
    }

    private static function allows(string $permission): bool
    {
        return app(PermissionService::class)->allowsCurrent($permission);
    }

    private static function done(string $key): void
    {
        Notification::make()->success()->title(__($key))->send();
    }
}
