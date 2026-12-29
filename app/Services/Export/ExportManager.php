<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\AuditAction;
use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Jobs\ExportCatalog;
use App\Jobs\ExportCertificateBatchPdf;
use App\Jobs\ExportCertificateBatchXlsx;
use App\Jobs\ExportCertificates;
use App\Jobs\ExportLoyaltyTransactions;
use App\Jobs\ExportOrders;
use App\Jobs\ExportPriceList;
use App\Jobs\ExportPromoBatch;
use App\Jobs\ExportReturns;
use App\Jobs\ExportReviews;
use App\Jobs\ExportSalesReport;
use App\Jobs\ExportSegmentCustomers;
use App\Jobs\ExportStockMovements;
use App\Jobs\ExportStocktake;
use App\Models\CustomerSegment;
use App\Models\Export;
use App\Models\GiftCertificateBatch;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\B2b\PriceLists\PriceListExporter;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Pricing\ContractPrices;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\StocktakeService;
use App\Settings\WarehouseSettings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Starts exports and keeps the journal (EX-03): small exports (up to `shop.export_sync_limit` rows) are built
 * at once, larger ones in the queue. Files live on the private disk in `exports/{id}/` for 7 days.
 *
 * @phpstan-import-type Filters from CatalogExporter
 * @phpstan-import-type Params from \App\Services\Orders\OrderQuery
 */
final class ExportManager
{
    public const DISK = 'local';

    public function __construct(
        private readonly CatalogExporter $catalog,
        private readonly OrdersExporter $orders,
        private readonly PromoBatchExporter $promoBatches,
        private readonly SalesReportExporter $salesReport,
        private readonly ReviewsExporter $reviews,
        private readonly StockMovementsExporter $movements,
        private readonly PermissionService $permissions,
        private readonly StocktakeExporter $stocktake,
        private readonly ReturnsExporter $returns,
        private readonly SegmentCustomersExporter $segmentCustomers,
        private readonly CertificateExporter $certificates,
        private readonly LoyaltyExporter $loyalty,
        private readonly CertificateBatchExporter $certificateBatches,
        private readonly PriceListExporter $priceLists,
    ) {}

    /** How long a file with certificate codes stays (GC-30). */
    public const CODE_FILES_HOURS = 24;

    /**
     * GC-30: a file of a batch holds codes: `gift_certificates.reveal`, or the author of the batch who may issue.
     */
    public function mayExportBatch(User $user, int $batchId): bool
    {
        if (! app(CertificateFeatures::class)->sectionVisible() || ! $this->permissions->allows($user, 'gift_certificates.view')) {
            return false;
        }

        if ($this->permissions->allows($user, 'gift_certificates.reveal')) {
            return true;
        }

        return $this->permissions->allows($user, 'gift_certificates.create')
            && GiftCertificateBatch::query()->whereKey($batchId)->where('issued_by_user_id', $user->id)->exists();
    }

    /** SG-09: the switch, `segments.export` and `customers.view`. */
    public function mayExportSegment(User $user): bool
    {
        return app(MarketingFeatures::class)->segments() && $this->permissions->allowsAll($user, ['segments.export', 'customers.view']);
    }

    /** RT-23: the switch, `orders.export` and `returns.view`. */
    public function mayExportReturns(User $user): bool
    {
        return app(WarehouseSettings::class)->returns_enabled && $this->permissions->allowsAll($user, ['orders.export', 'returns.view']);
    }

    /**
     * Rows an export with these parameters would have.
     *
     * @param  array<string, mixed>  $filters  catalog {@see Filters} or request {@see Params}
     */
    public function count(ExportType $type, array $filters): int
    {
        /** @var Filters&Params $filters */
        return match ($type) {
            ExportType::Catalog => $this->catalog->count($filters),
            ExportType::Orders => $this->orders->count($filters),
            ExportType::PromoBatch => $this->promoBatches->count($filters),
            ExportType::SalesReport => $this->salesReport->count($filters),
            ExportType::Reviews => $this->reviews->count($filters),
            ExportType::StockMovements => $this->movements->count($filters),
            ExportType::Stocktake => $this->stocktake->count($filters),
            ExportType::Returns => $this->returns->count($filters),
            ExportType::SegmentCustomers => $this->segmentCustomers->count($filters),
            ExportType::Certificates => $this->certificates->count(),
            ExportType::LoyaltyTransactions => $this->loyalty->count($filters),
            ExportType::CertificateBatchPdf => $this->certificateBatches->pdfCount($filters),
            ExportType::CertificateBatchXlsx => $this->certificateBatches->count($filters),
            ExportType::ContractPriceList => $this->priceLists->count($filters),
            default => throw new InvalidArgumentException('Not a staff export: '.$type->value),
        };
    }

    /**
     * @param  array<string, mixed>  $filters  catalog {@see Filters} or request {@see Params}
     */
    public function request(ExportType $type, array $filters, ?User $user): Export
    {
        // RB-11: a staff member needs the right of the export type; no user means a system action.
        $permission = match ($type) {
            ExportType::Orders => 'orders.export',
            ExportType::PromoBatch => 'promo_codes.generate',
            ExportType::Catalog => 'exports.create',
            ExportType::SalesReport => 'reports.export',
            ExportType::Reviews => 'reviews.export',
            ExportType::StockMovements => 'stock_movements.export',
            ExportType::Stocktake => 'stocktakes.view',
            ExportType::Returns => 'orders.export',
            ExportType::SegmentCustomers => 'segments.export',
            ExportType::Certificates => 'gift_certificates.export',
            ExportType::LoyaltyTransactions => 'loyalty.export',
            ExportType::ContractPriceList => 'price_lists.view',
            // The right of a batch file depends on the author: checked below.
            ExportType::CertificateBatchPdf, ExportType::CertificateBatchXlsx => null,
            default => throw new InvalidArgumentException('Not a staff export: '.$type->value),
        };

        if ($user !== null && $permission !== null && ! $this->permissions->allows($user, $permission)) {
            throw new AuthorizationException;
        }

        // GC-30: codes leave the system only for a signed-in staff member.
        if ($type->holdsCertificateCodes() && ($user === null || ! $this->mayExportBatch($user, (int) ($filters['batch_id'] ?? 0)))) {
            throw new AuthorizationException;
        }

        // GC-28: no file of a section that does not exist.
        if ($type === ExportType::Certificates && ! app(CertificateFeatures::class)->sectionVisible()) {
            throw new AuthorizationException;
        }

        // LP-33: only while points are on.
        if ($type === ExportType::LoyaltyTransactions && ! app(LoyaltyFeatures::class)->enabled()) {
            throw new AuthorizationException;
        }

        // IV-01: no report of a switched-off feature.
        if ($type === ExportType::Stocktake && ! app(WarehouseSettings::class)->stocktaking_enabled) {
            throw new AuthorizationException;
        }

        // IV-06: a report shows the book stock, which a blind count hides until the stocktake is posted.
        if ($type === ExportType::Stocktake && $user !== null
            && ! app(StocktakeService::class)->mayReadBook($user, Stocktake::query()->findOrFail((int) ($filters['stocktake_id'] ?? 0)))) {
            throw new AuthorizationException;
        }

        if ($type === ExportType::Returns
            && (! app(WarehouseSettings::class)->returns_enabled || ($user !== null && ! $this->mayExportReturns($user)))) {
            throw new AuthorizationException;
        }

        // SG-09: contacts leave the system only for a signed-in staff member with both rights.
        if ($type === ExportType::SegmentCustomers && ($user === null || ! $this->mayExportSegment($user))) {
            throw new AuthorizationException;
        }

        // RP-14, NF-82: whether the file has cost and margin is decided here, never by the caller, and kept with the export.
        if ($type === ExportType::SalesReport) {
            $filters['margin'] = $user !== null && $this->permissions->allows($user, 'reports.margin');
        }

        // RV-30: order numbers only for those who see requests; decided here and kept with the export.
        if ($type === ExportType::Reviews) {
            $filters['order_number'] = $user !== null && $this->permissions->allows($user, 'orders.view');
        }

        // CP-01: no file of a switched off function.
        if ($type === ExportType::ContractPriceList && ! app(ContractPrices::class)->enabled()) {
            throw new AuthorizationException;
        }

        $rows = $this->count($type, $filters);

        if ($type === ExportType::Reviews && $rows > ReviewsExporter::MAX_ROWS) {
            throw new InvalidArgumentException(__('reviews.export.too_many', ['max' => ReviewsExporter::MAX_ROWS]));
        }

        if ($type === ExportType::StockMovements && $rows > StockMovementsExporter::MAX_ROWS) {
            throw new InvalidArgumentException(__('stock_journal.export.too_many', ['max' => StockMovementsExporter::MAX_ROWS]));
        }

        $segment = $type === ExportType::SegmentCustomers
            ? CustomerSegment::query()->findOrFail((int) ($filters['segment_id'] ?? 0))
            : null;

        $export = Export::query()->create([
            'user_id' => $user?->id,
            'type' => $type,
            'status' => ExportStatus::Queued,
            'params' => $filters,
            'rows' => 0,
        ]);

        // SG-13: the journal names the segment and the number of rows, never the people.
        if ($segment !== null) {
            app(AuditLogger::class)->record(AuditAction::SegmentExported, $user, $segment, ['name' => $segment->name, 'members' => $rows]);
        }

        // A PDF of certificates is heavy to lay out: always in the queue.
        if ($rows <= (int) config('shop.export_sync_limit') && $type !== ExportType::CertificateBatchPdf) {
            $this->generate($export, notify: false);

            return $export->refresh();
        }

        match ($type) {
            ExportType::Catalog => ExportCatalog::dispatch($export->id),
            ExportType::Orders => ExportOrders::dispatch($export->id),
            ExportType::PromoBatch => ExportPromoBatch::dispatch($export->id),
            ExportType::SalesReport => ExportSalesReport::dispatch($export->id),
            ExportType::Reviews => ExportReviews::dispatch($export->id),
            ExportType::StockMovements => ExportStockMovements::dispatch($export->id),
            ExportType::Stocktake => ExportStocktake::dispatch($export->id),
            ExportType::Returns => ExportReturns::dispatch($export->id),
            ExportType::SegmentCustomers => ExportSegmentCustomers::dispatch($export->id),
            ExportType::Certificates => ExportCertificates::dispatch($export->id),
            ExportType::LoyaltyTransactions => ExportLoyaltyTransactions::dispatch($export->id),
            ExportType::CertificateBatchPdf => ExportCertificateBatchPdf::dispatch($export->id),
            ExportType::CertificateBatchXlsx => ExportCertificateBatchXlsx::dispatch($export->id),
            ExportType::ContractPriceList => ExportPriceList::dispatch($export->id),
        };

        return $export;
    }

    /**
     * Build the file of a queued export. Used by the job and for small synchronous exports.
     */
    public function generate(Export $export, bool $notify = true): Export
    {
        $export->update(['status' => ExportStatus::Processing, 'failure_message' => null]);

        $relative = 'exports/'.$export->id.'/'.$export->type->value.'-'.now()->format('Ymd-His').'.'.$export->type->extension();
        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory(dirname($relative));

        try {
            $params = $export->params ?? [];
            $rows = match ($export->type) {
                ExportType::Catalog => $this->catalog->export($params, $disk->path($relative)),
                ExportType::Orders => $this->orders->export($params, $disk->path($relative)),
                ExportType::PromoBatch => $this->promoBatches->export($params, $disk->path($relative)),
                ExportType::SalesReport => $this->salesReport->export($params, $disk->path($relative)),
                ExportType::Reviews => $this->reviews->export($params, $disk->path($relative)),
                ExportType::StockMovements => $this->movements->export($params, $disk->path($relative)),
                ExportType::Stocktake => $this->stocktake->export($params, $disk->path($relative)),
                ExportType::Returns => $this->returns->export($params, $disk->path($relative)),
                ExportType::SegmentCustomers => $this->segmentCustomers->export($params, $disk->path($relative)),
                ExportType::Certificates => $this->certificates->export($disk->path($relative)),
                ExportType::LoyaltyTransactions => $this->loyalty->export($params, $disk->path($relative)),
                ExportType::CertificateBatchPdf => $this->certificateBatches->exportPdf($params, $disk->path($relative)),
                ExportType::CertificateBatchXlsx => $this->certificateBatches->exportTable($params, $disk->path($relative)),
                ExportType::ContractPriceList => $this->priceLists->export((int) ($params['price_list_id'] ?? 0), $disk->path($relative)),
                default => throw new InvalidArgumentException('Not a staff export: '.$export->type->value),
            };
        } catch (Throwable $e) {
            $disk->delete($relative);
            $export->update(['status' => ExportStatus::Failed, 'failure_message' => mb_substr($e->getMessage(), 0, 1000)]);

            if ($notify) {
                $this->notify($export, failed: true);
            }

            throw $e;
        }

        $export->update(['status' => ExportStatus::Completed, 'file_path' => $relative, 'rows' => $rows]);

        if ($notify) {
            $this->notify($export);
        }

        return $export;
    }

    /**
     * A file built in steps by its own job is ready.
     */
    public function complete(Export $export, string $relative, int $rows): void
    {
        $export->update(['status' => ExportStatus::Completed, 'file_path' => $relative, 'rows' => $rows]);
        $this->notify($export);
    }

    public function markFailed(Export $export, string $message): void
    {
        $export->update(['status' => ExportStatus::Failed, 'failure_message' => mb_substr($message, 0, 1000)]);
        $this->notify($export, failed: true);
    }

    /**
     * GC-30: a file with codes is not handed out after its term, whether or not the cleanup has removed it yet.
     */
    public function codeFileExpired(Export $export): bool
    {
        return $export->type->holdsCertificateCodes()
            && ($export->created_at === null || $export->created_at->lessThan(now()->subHours(self::CODE_FILES_HOURS)));
    }

    public function fileExists(Export $export): bool
    {
        return $export->status === ExportStatus::Completed
            && $export->file_path !== null
            && Storage::disk(self::DISK)->exists($export->file_path);
    }

    /**
     * Delete files of exports older than the given number of days (default `shop.export_retention_days`);
     * the journal rows stay. Returns the number of purged files.
     */
    public function purgeOlderThan(?int $days = null, ?float $deadline = null): int
    {
        $days ??= (int) config('shop.export_retention_days');
        $disk = Storage::disk(self::DISK);
        $purged = $this->purgeCodeFiles($deadline);

        Export::query()
            ->whereNotNull('file_path')
            // Customer exports have their own, much shorter life (CX-07): see CustomerExportService::purgeExpired().
            ->whereNull('customer_id')
            ->where('created_at', '<', now()->subDays($days))
            // lazyById, not each(): offset paging would skip rows because the loop clears file_path.
            ->lazyById(500)
            ->takeUntil(fn (): bool => $deadline !== null && microtime(true) >= $deadline)
            ->each(function (Export $export) use ($disk, &$purged): void {
                $disk->deleteDirectory('exports/'.$export->id);
                $export->update(['file_path' => null]);
                $purged++;
            });

        return $purged;
    }

    /**
     * GC-30, NF-150: files with certificate codes live 24 hours, whatever the retention of the other exports.
     */
    private function purgeCodeFiles(?float $deadline): int
    {
        $disk = Storage::disk(self::DISK);
        $purged = 0;

        Export::query()
            ->whereNotNull('file_path')
            ->whereIn('type', [ExportType::CertificateBatchPdf->value, ExportType::CertificateBatchXlsx->value])
            ->where('created_at', '<', now()->subHours(self::CODE_FILES_HOURS))
            ->lazyById(500)
            ->takeUntil(fn (): bool => $deadline !== null && microtime(true) >= $deadline)
            ->each(function (Export $export) use ($disk, &$purged): void {
                $disk->deleteDirectory('exports/'.$export->id);
                $export->update(['file_path' => null]);
                $purged++;
            });

        return $purged;
    }

    private function notify(Export $export, bool $failed = false): void
    {
        $user = $export->user;

        if ($user === null) {
            return;
        }

        $notification = Notification::make();

        if ($failed) {
            $notification->danger()->title(__('export.notifications.failed'));
        } else {
            $notification->success()
                ->title(__('export.notifications.ready', ['rows' => $export->rows]))
                ->body($export->type->holdsCertificateCodes()
                    ? __('certificates.export.ready_body', ['hours' => self::CODE_FILES_HOURS])
                    : __('export.notifications.ready_body', ['days' => config('shop.export_retention_days')]))
                ->actions([
                    Action::make('download')
                        ->label(__('export.notifications.download'))
                        ->button()
                        ->url(route('admin.exports.download', $export), shouldOpenInNewTab: true),
                ]);
        }

        $notification->sendToDatabase($user);
    }
}
