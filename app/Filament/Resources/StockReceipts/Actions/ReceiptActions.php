<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Actions;

use App\Enums\StockDocumentStatus;
use App\Exceptions\SalesException;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\WarehousePdfRenderer;
use App\Support\AtomicRateLimiter;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The actions of a receipt (RC-05, RC-06, RC-08, RC-10, RC-11), shared by the edit and view pages.
 */
final class ReceiptActions
{
    /** NF-111: PDF files per minute and staff member. */
    private const PDF_PER_MINUTE = 10;

    /**
     * «Провести» with the preview of RC-05. `$prepare` saves the open form and returns the version to post.
     *
     * @param  (Closure(): int)|null  $prepare
     */
    public static function post(?Closure $prepare = null): Action
    {
        return Action::make('post')
            ->label(__('receiving.actions.post'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (StockReceipt $record): bool => $record->status === StockDocumentStatus::Draft && Gate::allows('post', $record))
            ->modalHeading(fn (StockReceipt $record): string => __('receiving.actions.post_heading', ['number' => $record->number]))
            ->modalDescription(__('help_actions.warehouse.receipt_post'))
            ->modalWidth('5xl')
            ->modalSubmitActionLabel(__('receiving.actions.post'))
            ->mountUsing(function (Action $action, StockReceipt $record) use ($prepare): void {
                $version = $prepare === null ? $record->version : $prepare();
                $action->arguments(['version' => $version]);
            })
            ->modalContent(fn (StockReceipt $record): View => view('filament.receiving.preview', [
                'receipt' => $record->refresh(),
                'preview' => app(ReceivingService::class)->preview($record),
            ]))
            ->action(function (StockReceipt $record, array $arguments) use ($prepare): void {
                $version = (int) ($arguments['version'] ?? ($prepare === null ? $record->version : $prepare()));
                $receipt = self::run(fn (ReceivingService $service, User $user): StockReceipt => $service->post($record->id, $version, $user));
                Notification::make()->success()->title(__('receiving.actions.posted', ['number' => $receipt->number]))->send();
                redirect(StockReceiptResource::getUrl('view', ['record' => $receipt]));
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancelReceipt')
            ->label(__('receiving.actions.cancel'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (StockReceipt $record): bool => $record->status === StockDocumentStatus::Posted && Gate::allows('post', $record))
            ->modalHeading(fn (StockReceipt $record): string => __('receiving.actions.cancel_heading', ['number' => $record->number]))
            ->modalDescription(__('receiving.actions.cancel_description'))
            ->schema([Textarea::make('reason')->label(__('receiving.fields.cancel_reason'))->helperText(__('receiving.hints.cancel_reason'))->required()->maxLength(500)])
            ->action(function (StockReceipt $record, array $data): void {
                $kept = self::run(fn (ReceivingService $service, User $user): array => $service->cancel($record->id, (string) $data['reason'], $record->version, $user));

                $notification = Notification::make()->title(__('receiving.actions.cancelled', ['number' => $record->number]));
                $kept === []
                    ? $notification->success()
                    : $notification->warning()->persistent()->body(__('receiving.actions.prices_kept', ['items' => implode('; ', array_slice($kept, 0, 30))]));
                $notification->send();
                redirect(StockReceiptResource::getUrl('view', ['record' => $record]));
            });
    }

    public static function delete(): Action
    {
        return Action::make('deleteReceipt')
            ->label(__('receiving.actions.delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (StockReceipt $record): bool => Gate::allows('delete', $record))
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.warehouse.receipt_delete'))
            ->action(function (StockReceipt $record): void {
                self::run(function (ReceivingService $service, User $user) use ($record): bool {
                    $service->delete($record->id, $record->fresh()->version ?? $record->version, $user);

                    return true;
                });
                Notification::make()->success()->title(__('receiving.actions.deleted'))->send();
                redirect(StockReceiptResource::getUrl('index'));
            });
    }

    public static function copy(): Action
    {
        return Action::make('copyReceipt')
            ->label(__('receiving.actions.copy'))
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('create', StockReceipt::class))
            ->requiresConfirmation()
            ->action(function (StockReceipt $record): void {
                ['receipt' => $copy, 'skipped' => $skipped] = self::run(fn (ReceivingService $service, User $user): array => $service->copy($record, $user));
                $notification = Notification::make()->title(__('receiving.actions.copied', ['number' => $copy->number]));
                $skipped === []
                    ? $notification->success()
                    : $notification->warning()->persistent()->body(__('receiving.actions.copy_skipped', ['items' => implode('; ', array_slice($skipped, 0, 30))]));
                $notification->send();
                redirect(StockReceiptResource::getUrl('edit', ['record' => $copy]));
            });
    }

    public static function pdf(): Action
    {
        return Action::make('pdf')
            ->label(__('receiving.actions.pdf'))
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->visible(fn (StockReceipt $record): bool => Gate::allows('view', $record))
            ->action(function (StockReceipt $record): ?StreamedResponse {
                abort_unless(Gate::allows('view', $record), 403);

                if (AtomicRateLimiter::hit('warehouse-pdf:'.Auth::id(), 60) > self::PDF_PER_MINUTE) {
                    Notification::make()->warning()->title(__('receiving.errors.rate_limit'))->send();

                    return null;
                }

                $pdf = app(WarehousePdfRenderer::class)->receipt($record->refresh());

                return response()->streamDownload(fn () => print ($pdf), 'receipt-'.$record->id.'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }

    /**
     * «Движение по документу» (RC-10): the journal filtered by the number.
     */
    public static function movements(): Action
    {
        return Action::make('movements')
            ->label(__('receiving.actions.movements'))
            ->icon(Heroicon::OutlinedArrowsUpDown)
            ->color('gray')
            ->visible(fn (StockReceipt $record): bool => $record->posted_at !== null && StockMovementResource::canAccess())
            ->url(fn (StockReceipt $record): string => StockMovementResource::getUrl('index', ['filters' => [
                'period' => ['preset' => 'custom', 'from' => $record->posted_at?->toDateString(), 'until' => ($record->cancelled_at ?? now())->toDateString()],
                'source_type' => ['value' => 'receipt'],
            ], 'search' => $record->number]));
    }

    /**
     * @template T
     *
     * @param  Closure(ReceivingService, User): T  $work
     * @return T
     */
    private static function run(Closure $work): mixed
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return $work(app(ReceivingService::class), $user);
        } catch (SalesException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }
    }
}
