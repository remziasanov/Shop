<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Actions;

use App\Enums\ExportType;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Export\StockMovementsExporter;
use App\Settings\WarehouseSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * «Скачать Excel» of the journal by the current filters (SJ-15).
 */
final class ExportMovementsAction
{
    /**
     * @param  Closure(): array<string, mixed>  $params
     */
    public static function make(Closure $params): Action
    {
        return Action::make('exportMovements')
            ->label(__('stock_journal.export.action'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (): bool => self::allowed())
            ->action(function () use ($params): void {
                abort_unless(self::allowed(), 403);
                $filters = $params();

                if (app(StockMovementsExporter::class)->count($filters) > StockMovementsExporter::MAX_ROWS) {
                    Notification::make()->warning()->title(__('stock_journal.export.too_many', ['max' => StockMovementsExporter::MAX_ROWS]))->send();

                    return;
                }

                $user = Auth::user();
                ListExports::start($filters, $user instanceof User ? $user : null, ExportType::StockMovements);
            });
    }

    private static function allowed(): bool
    {
        return app(WarehouseSettings::class)->journal_enabled && Gate::allows('export', StockMovement::class);
    }
}
