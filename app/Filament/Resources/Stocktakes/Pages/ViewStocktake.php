<?php

declare(strict_types=1);

namespace App\Filament\Resources\Stocktakes\Pages;

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Enums\StocktakeScope;
use App\Enums\StocktakeStatus;
use App\Enums\StocktakeUncounted;
use App\Filament\Resources\Stocktakes\StocktakeResource;
use App\Services\Export\ExportManager;
use App\Services\Export\StocktakeExporter;
use App\Services\Warehouse\StocktakeReport;
use App\Support\AtomicRateLimiter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The overview of a stocktake: state, progress of the background work with the browser fallback (IV-07, IV-10),
 * totals and the actions.
 */
class ViewStocktake extends StocktakePage
{
    protected string $view = 'filament.resources.stocktakes.view';

    /** NF-111: files a staff member may upload per minute. */
    private const FILES_PER_MINUTE = 10;

    private ?int $ordersChangedCount = null;

    /**
     * IV-10: one step of the work from the browser; true while more is left.
     */
    public function processStep(): bool
    {
        $more = $this->attempt(fn (): bool => $this->service()->browserStep($this->stocktake(), $this->user()));
        $this->forgetStocktake();

        return (bool) $more;
    }

    protected function isRunning(): bool
    {
        return in_array($this->stocktake()->status, [StocktakeStatus::Loading, StocktakeStatus::Posting], true);
    }

    protected function needsFallback(): bool
    {
        return $this->service()->needsFallback($this->stocktake());
    }

    protected function mayReadBook(): bool
    {
        return $this->service()->mayReadBook($this->user(), $this->stocktake());
    }

    /** IV-10: the browser fallback is offered to those who may do what is left. */
    protected function mayContinue(): bool
    {
        return $this->service()->may($this->user(), $this->stocktake()->status === StocktakeStatus::Posting ? 'post' : 'update');
    }

    /**
     * @return array<string, int>
     */
    protected function totals(): array
    {
        return app(StocktakeReport::class)->totals($this->stocktake());
    }

    /**
     * @return list<array{sku: string, name: string, variant_label: string|null, stock: int, reserved: int}>
     */
    protected function overReserved(): array
    {
        return app(StocktakeReport::class)->overReserved($this->stocktake());
    }

    protected function getHeaderActions(): array
    {
        $isDraft = fn (): bool => $this->stocktake()->status === StocktakeStatus::Draft;
        $may = fn (string $ability): bool => $this->service()->may($this->user(), $ability);

        return [
            Action::make('count')
                ->label(__('stocktaking.actions.count'))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (): bool => $isDraft() && $may('update'))
                ->url(fn (): string => StocktakeResource::getUrl('count', ['record' => $this->stocktake()])),
            Action::make('report')
                ->label(__('stocktaking.actions.report'))
                ->icon(Heroicon::OutlinedScale)
                ->color('gray')
                ->visible(fn (): bool => $this->stocktake()->status !== StocktakeStatus::Loading && $this->mayReadBook())
                ->url(fn (): string => StocktakeResource::getUrl('report', ['record' => $this->stocktake()])),
            Action::make('download_list')
                ->label(__('stocktaking.actions.download_list'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => $isDraft() && $this->stocktake()->lines_total > 0)
                ->action(fn (): Response => $this->downloadList()),
            Action::make('upload')
                ->label(__('stocktaking.actions.upload'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->visible(fn (): bool => $isDraft() && $may('update'))
                ->modalDescription(__('stocktaking.upload.help'))
                ->schema([
                    FileUpload::make('file')
                        ->label(__('stocktaking.upload.file'))
                        ->storeFiles(false)
                        ->maxSize(10240)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $file = $data['file'];

                    if (! $file instanceof TemporaryUploadedFile) {
                        return;
                    }

                    try {
                        // NF-111: the same quota as the files of a receipt.
                        if (AtomicRateLimiter::hit('warehouse-upload:'.Auth::id(), 60) > self::FILES_PER_MINUTE) {
                            Notification::make()->warning()->title(__('stocktaking.errors.rate_limit'))->send();

                            throw new Halt;
                        }

                        $this->attempt(fn () => $this->service()->attachFile($this->stocktake(), (string) $file->getRealPath(), $file->getClientOriginalName(), $this->user()));
                        $this->forgetStocktake();
                    } finally {
                        $file->delete();
                    }
                }),
            Action::make('refresh_uncounted')
                ->label(__('stocktaking.actions.refresh_uncounted'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('stocktaking.confirm.refresh_uncounted'))
                ->visible(fn (): bool => $isDraft() && $may('update'))
                ->action(function (): void {
                    $count = $this->attempt(fn (): int => $this->service()->refreshBook($this->stocktake(), $this->user()));

                    if ($count !== null) {
                        Notification::make()->success()->title(__('stocktaking.notifications.refreshed', ['count' => $count]))->send();
                    }
                }),
            Action::make('refresh_changed')
                ->label(__('stocktaking.actions.refresh_changed'))
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription(__('stocktaking.confirm.refresh_changed'))
                ->visible(fn (): bool => $isDraft() && $may('update') && $this->ordersChangedCount() > 0)
                ->action(function (): void {
                    $count = $this->attempt(fn (): int => $this->service()->refreshBook($this->stocktake(), $this->user(), ordersChanged: true));
                    $this->forgetStocktake();
                    $this->ordersChangedCount = null;

                    if ($count !== null) {
                        Notification::make()->success()->title(__('stocktaking.notifications.refreshed', ['count' => $count]))->send();
                    }
                }),
            Action::make('export_report')
                ->label(__('stocktaking.actions.export'))
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('gray')
                ->visible(fn (): bool => $this->stocktake()->status !== StocktakeStatus::Loading && $this->mayReadBook())
                ->action(fn (): ?Response => $this->exportReport()),
            Action::make('post')
                ->label(__('stocktaking.actions.post'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (): bool => $isDraft() && $may('post'))
                ->requiresConfirmation()
                ->modalHeading(__('stocktaking.confirm.post_heading'))
                ->modalDescription(fn (): string => $this->postDescription())
                ->action(function (): void {
                    $this->attempt(fn () => $this->service()->post($this->stocktake(), $this->user()));
                    $this->forgetStocktake();
                }),
            Action::make('delete')
                ->label(__('stocktaking.actions.delete'))
                ->color('danger')
                ->icon(Heroicon::OutlinedTrash)
                ->visible(fn (): bool => in_array($this->stocktake()->status, [StocktakeStatus::Draft, StocktakeStatus::Loading], true) && $may('delete'))
                ->requiresConfirmation()
                ->modalDescription(__('help_actions.warehouse.stocktake_delete'))
                ->action(function (): void {
                    if ($this->attempt(function (): bool {
                        $this->service()->delete($this->stocktake(), $this->user());

                        return true;
                    }) === true) {
                        $this->redirect(StocktakeResource::getUrl('index'));
                    }
                }),
        ];
    }

    /**
     * IV-09: the totals shown before posting.
     */
    protected function postDescription(): string
    {
        $totals = $this->totals();
        $zero = $this->stocktake()->uncounted === StocktakeUncounted::Zero;

        $changed = app(StocktakeReport::class)->ordersChangedToPost($this->stocktake());
        $warning = $changed === 0 ? '' : ' '.__('stocktaking.confirm.post_orders_changed', ['count' => $changed]);

        return __('stocktaking.confirm.post', [
            'surplus' => $totals['surplus_units'],
            'surplus_positions' => $totals['surplus_positions'],
            'shortage' => $totals['shortage_units'],
            'shortage_positions' => $totals['shortage_positions'],
        ]).' '.__($zero ? 'stocktaking.confirm.post_zero' : 'stocktaking.confirm.post_skip', ['count' => $totals['uncounted']])
            .($totals['problem'] === 0 ? '' : ' '.__('stocktaking.confirm.post_problem', ['count' => $totals['problem']]))
            .$warning;
    }

    /** IV-05: lines whose quantity in unshipped orders is not the one of the snapshot. */
    protected function ordersChangedCount(): int
    {
        return $this->ordersChangedCount ??= app(StocktakeReport::class)->ordersChanged($this->stocktake())->count('stocktake_items.id');
    }

    protected function scopeLabel(): string
    {
        /** @var StocktakeScope $scope */
        $scope = $this->stocktake()->scope;

        return $scope->label();
    }

    private function downloadList(): Response
    {
        $stocktake = $this->stocktake();
        $path = (string) tempnam(sys_get_temp_dir(), 'stocktake');

        try {
            app(StocktakeExporter::class)->countList($stocktake, $path, ! $stocktake->hide_book_qty);
        } catch (Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return response()->download($path, $stocktake->number.'.xlsx')->deleteFileAfterSend();
    }

    private function exportReport(): ?Response
    {
        $export = $this->attempt(fn () => app(ExportManager::class)->request(ExportType::Stocktake, ['stocktake_id' => $this->stocktake()->id], $this->user()));

        if ($export === null) {
            return null;
        }

        if ($export->status === ExportStatus::Completed && $export->file_path !== null) {
            return Storage::disk(ExportManager::DISK)->download($export->file_path, basename($export->file_path));
        }

        Notification::make()->info()->title(__('stocktaking.notifications.export_queued'))->send();

        return null;
    }
}
