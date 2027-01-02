<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftCertificateBatches;

use App\Enums\CertificateBatchStatus;
use App\Enums\ExportType;
use App\Exceptions\CertificateException;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\GiftCertificateBatches\Pages\ListGiftCertificateBatches;
use App\Filament\Resources\GiftCertificates\GiftCertificateResource;
use App\Filament\Support\EmptyState;
use App\Models\GiftCertificateBatch;
use App\Models\User;
use App\Services\Certificates\CertificateBatchService;
use App\Services\Export\CertificateBatchExporter;
use App\Services\Export\ExportManager;
use App\Services\Users\PermissionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Batches of certificates (GC-06, GC-30): progress and the files to print. Not in the menu: opened from the list.
 */
class GiftCertificateBatchResource extends Resource
{
    protected static ?string $model = GiftCertificateBatch::class;

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'certificate-batches';

    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('certificates.batch_singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('certificates.batches');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'gift_certificate_batches')
            ->columns([
                TextColumn::make('name')->label(__('certificates.fields.batch_name'))->searchable()->wrap(),
                TextColumn::make('amount')->label(__('certificates.fields.amount'))->formatStateUsing(fn (string $state): string => GiftCertificateResource::money($state)),
                TextColumn::make('issued')->label(__('certificates.fields.progress'))
                    ->state(fn (GiftCertificateBatch $record): string => $record->issued.' / '.$record->count),
                TextColumn::make('status')->label(__('certificates.fields.status'))->badge()
                    ->formatStateUsing(fn (CertificateBatchStatus $state): string => $state->label()),
                TextColumn::make('created_at')->label(__('certificates.fields.issued_at'))->dateTime('d.m.Y H:i'),
            ])
            ->recordActions([
                self::files(ExportType::CertificateBatchPdf, 'batch_pdf'),
                self::files(ExportType::CertificateBatchXlsx, 'batch_xlsx'),
                Action::make('resume')
                    ->label(__('certificates.actions.resume'))
                    ->icon('heroicon-o-play')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (GiftCertificateBatch $record): bool => app(PermissionService::class)->allowsCurrent('gift_certificates.create')
                        && app(CertificateBatchService::class)->canResume($record))
                    ->action(function (GiftCertificateBatch $record): void {
                        $user = Auth::user();
                        abort_unless($user instanceof User, 403);

                        try {
                            app(CertificateBatchService::class)->resume($user, $record);
                        } catch (CertificateException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                        }
                    }),
            ])
            ->poll('10s')
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListGiftCertificateBatches::route('/')];
    }

    /**
     * «PDF» (one file per 25 certificates) and «Таблица»: queued through the export journal.
     */
    private static function files(ExportType $type, string $label): Action
    {
        return Action::make($label)
            ->label(__('certificates.actions.'.$label))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (GiftCertificateBatch $record): bool => $record->status === CertificateBatchStatus::Done && self::mayExport($record))
            ->requiresConfirmation()
            ->modalDescription(__('certificates.export.confirm', ['hours' => ExportManager::CODE_FILES_HOURS]))
            ->action(function (GiftCertificateBatch $record) use ($type): void {
                abort_unless(self::mayExport($record), 403);
                $user = Auth::user();

                if (! $user instanceof User) {
                    return;
                }

                $parts = $type === ExportType::CertificateBatchPdf ? range(0, max(0, $record->issued - 1), CertificateBatchExporter::PDF_PAGES) : [0];

                if (count($parts) === 1) {
                    ListExports::start(['batch_id' => $record->id, 'offset' => 0], $user, $type);

                    return;
                }

                foreach ($parts as $offset) {
                    app(ExportManager::class)->request($type, ['batch_id' => $record->id, 'offset' => $offset], $user);
                }

                Notification::make()->success()
                    ->title(__('certificates.notifications.parts_queued', ['count' => count($parts), 'size' => CertificateBatchExporter::PDF_PAGES]))
                    ->send();
            });
    }

    private static function mayExport(GiftCertificateBatch $batch): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(ExportManager::class)->mayExportBatch($user, $batch->id);
    }
}
