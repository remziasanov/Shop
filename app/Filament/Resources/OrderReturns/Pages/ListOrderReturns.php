<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Pages;

use App\Enums\ExportType;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Export\ExportManager;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListOrderReturns extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = OrderReturnResource::class;

    public static function helpPageId(): string
    {
        return 'list_order_returns';
    }

    protected function getHeaderActions(): array
    {
        return [
            // RT-23: the list as it is filtered.
            Action::make('export')
                ->label(__('returns.actions.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => self::mayExport())
                ->action(function (): void {
                    abort_unless(self::mayExport(), 403);
                    $user = Auth::user();

                    ListExports::start($this->exportParams(), $user instanceof User ? $user : null, ExportType::Returns);
                }),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function exportParams(): array
    {
        $period = $this->getTableFilterState('period') ?? [];

        return array_filter([
            'status' => $this->getTableFilterState('status')['value'] ?? null,
            'reason' => $this->getTableFilterState('reason')['value'] ?? null,
            'from' => $period['from'] ?? null,
            'until' => $period['until'] ?? null,
            'unpaid' => ($this->getTableFilterState('unpaid')['isActive'] ?? false) ? true : null,
        ], fn (mixed $value): bool => filled($value));
    }

    private static function mayExport(): bool
    {
        $user = Auth::user();

        return $user instanceof User && Gate::allows('viewAny', OrderReturn::class)
            && app(ExportManager::class)->mayExportReturns($user);
    }
}
