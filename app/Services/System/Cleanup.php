<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\ImportStatus;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Models\Import;
use App\Models\IndexNowUrl;
use App\Models\Review;
use App\Models\StaffSignIn;
use App\Models\Stocktake;
use App\Services\Automation\AutomationMaintenance;
use App\Services\Cart\CartService;
use App\Services\Cart\QuickOrderUploads;
use App\Services\Certificates\CertificatePersonalData;
use App\Services\Consent\CookieSettings;
use App\Services\Customers\Companies\CompanyAccountErasure;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Delivery\DeliveryRetention;
use App\Services\Export\CustomerExportService;
use App\Services\Export\ExportManager;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Import\ImportWizard;
use App\Services\Integrations\ApiMaintenance;
use App\Services\Integrations\Exchange\ExchangeMaintenance;
use App\Services\Integrations\Webhooks\WebhookMaintenance;
use App\Services\Marketing\Mailings\MailingMaintenance;
use App\Services\Marketing\MarketingRetention;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Services\Reviews\ReviewPhotos;
use App\Services\Search\SearchMissRecorder;
use App\Services\Segments\SegmentBuilder;
use App\Services\Stock\BackInStockService;
use App\Services\Stock\StockJournalPruner;
use App\Services\Users\AuditLogger;
use App\Services\Warehouse\StocktakeFileReader;
use App\Settings\LegalSettings;
use App\Settings\SecuritySettings;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Nightly housekeeping (`shop:cleanup`, TZ section 8): old carts, import and export files, abandoned uploads.
 * Idempotent; every step checks the time budget so a run stays well under a minute on shared hosting.
 */
final class Cleanup
{
    /** Age in hours after which temporary uploads are considered abandoned. */
    public const TEMP_HOURS = 24;

    public const CART_DAYS = 30;

    public const INDEXNOW_DAYS = 7;

    /** @var list<string> */
    public const TEMP_DIRECTORIES = ['tmp', ImportWizard::UPLOAD_DIRECTORY];

    public function __construct(
        private readonly CartService $carts,
        private readonly ExportManager $exports,
        private readonly CustomerExportService $customerExports,
        private readonly FileCachePurger $fileCache,
    ) {}

    /**
     * @param  bool  $exportsOnly  `shop:cleanup --exports`: only the export files and the customer exports
     * @return array{carts: int, imports: int, temp_files: int, exports: int, customer_exports: int, review_files: int, content_files: int, livewire: int, audit_log: int, customer_notifications: int, phone_verifications: int, stock_subscriptions: int, search_misses: int, feed: int, indexnow: int, stock_movements: int, stocktake_files: int, file_cache: int, marketing_messages: int, marketing_consents: int, segment_members: int, mailing_links: int, delivery: int, certificate_recipients: int, sign_ins: int, cookie_consents: int, webhook_deliveries: int, api_requests: int, api_idempotency_keys: int, exchange_runs: int, automation_runs: int, quick_order_uploads: int, company_invitations: int, company_payers: int, skipped: bool}
     */
    public function run(float $deadline, bool $exportsOnly = false): array
    {
        $summary = ['carts' => 0, 'imports' => 0, 'temp_files' => 0, 'exports' => 0, 'customer_exports' => 0, 'review_files' => 0, 'content_files' => 0, 'livewire' => 0, 'audit_log' => 0, 'customer_notifications' => 0, 'phone_verifications' => 0, 'stock_subscriptions' => 0, 'search_misses' => 0, 'feed' => 0, 'indexnow' => 0, 'stock_movements' => 0, 'stocktake_files' => 0, 'file_cache' => 0, 'marketing_messages' => 0, 'marketing_consents' => 0, 'segment_members' => 0, 'mailing_links' => 0, 'delivery' => 0, 'certificate_recipients' => 0, 'sign_ins' => 0, 'cookie_consents' => 0, 'webhook_deliveries' => 0, 'api_requests' => 0, 'api_idempotency_keys' => 0, 'exchange_runs' => 0, 'automation_runs' => 0, 'quick_order_uploads' => 0, 'company_invitations' => 0, 'company_payers' => 0, 'skipped' => false];

        $steps = [
            'carts' => fn (): int => $this->carts->clearOld(self::CART_DAYS, $deadline),
            'imports' => fn (): int => $this->purgeImports($deadline),
            'temp_files' => fn (): int => $this->purgeTemporary($deadline),
            'exports' => fn (): int => $this->exports->purgeOlderThan(null, $deadline),
            // CX-07: files and rows of customer exports past `expires_at` (24 hours by default).
            'customer_exports' => fn (): int => $this->customerExports->purgeExpired($deadline),
            // NF-91: folders of review photos left without a review.
            'review_files' => fn (): int => $this->purgeReviewFiles($deadline),
            // BL-25: covers and block images nothing refers to.
            'content_files' => fn (): int => app(OrphanImages::class)->purge($deadline),
            'livewire' => fn (): int => $this->purgeLivewire($deadline),
            // RB-12: the admin action journal is kept for `shop.audit_retention_days` days.
            'audit_log' => fn (): int => app(AuditLogger::class)->purgeOlderThan(),
            // CA-18: cabinet notifications are kept 90 days.
            'customer_notifications' => fn (): int => app(CustomerNotificationService::class)->purgeOlderThan(deadline: $deadline),
            // PV-08: phone verification records are kept 90 days.
            'phone_verifications' => fn (): int => app(PhoneVerificationService::class)->purgeOlderThan(deadline: $deadline),
            // BS-08: closed «back in stock» requests after 30 days, waiting ones after their term.
            'stock_subscriptions' => fn (): int => app(BackInStockService::class)->purge($deadline),
            // SR-05: «Искали — не нашли» keeps 90 days and at most 2000 rows.
            'search_misses' => fn (): int => app(SearchMissRecorder::class)->purge($deadline),
            // NF-75: feed part files older than a day and build rows beyond the last 30.
            'feed' => fn (): int => $this->deleteOldFiles(Storage::disk('local'), YmlFeedBuilder::PARTS_DIRECTORY, $deadline)
                + app(YmlFeedBuilder::class)->pruneBuilds()
                + $this->purgeFeedTemporary($deadline),
            // FD-21: addresses sent or queued more than 7 days ago and unchanged since.
            'indexnow' => fn (): int => $this->purgeIndexNow(),
            // SJ-16: journal rows older than the retention term.
            'stock_movements' => fn (): int => app(StockJournalPruner::class)->prune($deadline),
            // IV-07: files of stocktakes older than 30 days.
            'stocktake_files' => fn (): int => $this->purgeStocktakeFiles($deadline),
            // Expired files of the file cache are never read again, so Laravel never removes them itself.
            'file_cache' => fn (): int => $this->fileCache->purge($deadline),
            // NF-128: delivery journal, gone pickup points, old synchronisation reports.
            'delivery' => fn (): int => app(DeliveryRetention::class)->purge($deadline),
            // ML-11: the log of advertising messages older than the retention term.
            'marketing_messages' => fn (): int => app(MarketingRetention::class)->messages($deadline),
            // NF-122: the consent journal of customers anonymized longer ago than the term.
            'marketing_consents' => fn (): int => app(MarketingRetention::class)->consents($deadline),
            // NF-117: members of former segment builds.
            'segment_members' => fn (): int => app(SegmentBuilder::class)->purgeOldBuilds($deadline),
            // ML-18: system links of mailings finished long ago.
            'mailing_links' => fn (): int => app(MailingMaintenance::class)->expireLinks($deadline),
            // LJ-05: lines of the staff sign-in journal past their term; no query while the journal was never on.
            'sign_ins' => fn (): int => $this->purgeSignIns($deadline),
            // CK-15: the cookie consent journal past its term and the texts nothing refers to; no query while never on.
            'cookie_consents' => fn (): int => $this->purgeCookieConsents($deadline),
            // IX-10: the exchange journal and the processed files; no query while the exchange was never on.
            'exchange_runs' => fn (): int => app(ExchangeMaintenance::class)->purge($deadline),
            // WH-12: the webhook journal; no query while webhooks were never on.
            'webhook_deliveries' => fn (): int => app(WebhookMaintenance::class)->purge($deadline),
            // AR-07: the journal of the rules; no query while the rules were never on.
            'automation_runs' => fn (): int => app(AutomationMaintenance::class)->purge($deadline),
            // API-12: the request journal; no query while the API was never on.
            'api_requests' => fn (): int => app(ApiMaintenance::class)->purgeRequests($deadline),
            // API-10: stored Idempotency-Key answers older than a day.
            'api_idempotency_keys' => fn (): int => app(ApiMaintenance::class)->purgeIdempotencyKeys($deadline),
            // QO-03: quick order files and records after 24 hours; no query while the quick order was never on.
            'quick_order_uploads' => fn (): int => app(QuickOrderUploads::class)->purge($deadline),
            // NF-175: company invitations past their 7 days; no query while companies were never on.
            'company_invitations' => fn (): int => app(CompanyInvitationService::class)->purgeExpired($deadline),
            // CO-10: payer snapshots of closed companies still to anonymize; no query while companies were never on.
            'company_payers' => fn (): int => app(CompanyAccountErasure::class)->requeuePayerAnonymization($deadline),
            // NF-154: recipients of finished certificates without an account, 180 days later.
            'certificate_recipients' => fn (): int => app(CertificatePersonalData::class)->purgeRecipients($deadline),
        ];

        if ($exportsOnly) {
            $steps = array_intersect_key($steps, ['exports' => true, 'customer_exports' => true]);
        }

        foreach ($steps as $key => $step) {
            if (microtime(true) >= $deadline) {
                $summary['skipped'] = true;

                break;
            }

            $summary[$key] = $step();
        }

        return $summary;
    }

    private function purgeSignIns(float $deadline): int
    {
        $settings = app(SecuritySettings::class);

        if (! $settings->sign_in_journal_seen) {
            return 0;
        }

        $purged = 0;
        $before = now()->subDays($settings->sign_in_retention_days);

        do {
            $ids = StaffSignIn::query()->where('created_at', '<', $before)->orderBy('id')->limit(1000)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : StaffSignIn::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === 1000 && microtime(true) < $deadline);

        return $purged;
    }

    private function purgeCookieConsents(float $deadline): int
    {
        if (! app(LegalSettings::class)->cookie_journal_seen) {
            return 0;
        }

        $purged = 0;
        $before = now()->subDays(app(CookieSettings::class)->journalDays());

        do {
            $ids = CookieConsent::query()->where('created_at', '<', $before)->orderBy('id')->limit(1000)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : CookieConsent::query()->whereKey($ids->all())->delete();
            $purged += $deleted;
        } while ($deleted === 1000 && microtime(true) < $deadline);

        if (microtime(true) < $deadline) {
            CookieConsentText::query()
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('cookie_consents')->whereColumn('cookie_consents.text_hash', 'cookie_consent_texts.hash'))
                ->toBase()
                ->delete();
        }

        return $purged;
    }

    /**
     * IV-07: files of counted quantities are kept 30 days, as import files; folders of deleted stocktakes go after a
     * day. Returns the number of files removed.
     */
    private function purgeStocktakeFiles(float $deadline): int
    {
        $disk = Storage::disk(StocktakeFileReader::DISK);
        $expired = now()->subDays((int) config('shop.import_retention_days', 30))->getTimestamp();
        $orphaned = now()->subDay()->getTimestamp();
        $purged = 0;

        foreach (array_chunk($disk->directories(StocktakeFileReader::DIRECTORY), 500) as $chunk) {
            $ids = array_map(fn (string $path): int => (int) basename($path), $chunk);
            $existing = array_flip(Stocktake::query()->whereKey($ids)->pluck('id')->all());

            foreach ($chunk as $directory) {
                if (microtime(true) >= $deadline) {
                    return $purged;
                }

                $id = (int) basename($directory);
                $threshold = isset($existing[$id]) ? $expired : $orphaned;

                foreach ($disk->files($directory) as $file) {
                    if ($disk->lastModified($file) > $threshold) {
                        continue;
                    }

                    $disk->delete($file);
                    Stocktake::query()->whereKey($id)->where('file_path', $file)->toBase()->update(['file_path' => null]);
                    $purged++;
                }

                if ($disk->files($directory) === []) {
                    $disk->deleteDirectory($directory);
                }
            }
        }

        return $purged;
    }

    /**
     * RV-07: `reviews/{id}` without a review row, older than a day.
     */
    private function purgeReviewFiles(float $deadline): int
    {
        $disk = app(ReviewPhotos::class)->disk();
        $purged = 0;
        $threshold = now()->subDay()->getTimestamp();

        foreach (array_chunk($disk->directories(ReviewPhotos::ROOT), 500) as $chunk) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $ids = array_values(array_filter(array_map(fn (string $path): int => (int) basename($path), $chunk)));
            $existing = array_flip(Review::query()->whereKey($ids)->pluck('id')->all());

            foreach ($chunk as $directory) {
                if (isset($existing[(int) basename($directory)])) {
                    continue;
                }

                $files = $disk->allFiles($directory);

                if (array_filter($files, fn (string $file): bool => $disk->lastModified($file) > $threshold) !== []) {
                    continue;
                }

                $disk->deleteDirectory($directory);
                $purged++;
            }
        }

        return $purged;
    }

    /**
     * Deletes files of imports older than the retention period; the journal rows stay (IM-13).
     */
    private function purgeImports(float $deadline): int
    {
        $days = (int) config('shop.import_retention_days', 30);
        $disk = Storage::disk('local');
        $purged = 0;

        $running = array_map(fn (ImportStatus $s): string => $s->value, array_filter(ImportStatus::cases(), fn (ImportStatus $s): bool => $s->isRunning()));

        Import::query()
            ->whereNull('files_purged_at')
            ->where('created_at', '<', now()->subDays($days))
            // IX-06: a file that waits for a decision is still needed.
            ->whereNotIn('status', [...$running, ImportStatus::AwaitingDecision->value])
            ->eachById(function (Import $import) use ($disk, &$purged, $deadline): bool {
                if (microtime(true) >= $deadline) {
                    return false;
                }

                $disk->deleteDirectory('imports/'.$import->id);
                $import->update(['files_purged_at' => now()]);
                $purged++;

                return true;
            });

        return $purged;
    }

    /**
     * Abandoned uploads: `tmp/*` (product, category and home images) and `imports/uploads/` on the private disk.
     */
    private function purgeTemporary(float $deadline): int
    {
        $count = 0;

        foreach (self::TEMP_DIRECTORIES as $directory) {
            $count += $this->deleteOldFiles(Storage::disk('local'), $directory, $deadline);
        }

        return $count;
    }

    /**
     * Temporary files of a feed publication that was killed (`feeds/.yml-*.tmp`).
     */
    private function purgeFeedTemporary(float $deadline): int
    {
        $disk = Storage::disk('local');
        $threshold = now()->subHours(self::TEMP_HOURS)->getTimestamp();
        $deleted = 0;

        foreach ($disk->files('feeds') as $path) {
            if (microtime(true) < $deadline && str_ends_with($path, '.tmp') && $disk->lastModified($path) < $threshold && $disk->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function purgeIndexNow(): int
    {
        $cutoff = now()->subDays(self::INDEXNOW_DAYS);

        return IndexNowUrl::query()
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query->whereNull('sent_at')->orWhere('sent_at', '<', $cutoff))
            ->delete();
    }

    /**
     * Livewire temporary uploads (`livewire-tmp`) older than a day.
     */
    private function purgeLivewire(float $deadline): int
    {
        $diskName = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');
        $directory = trim((string) (config('livewire.temporary_file_upload.directory') ?: 'livewire-tmp'), '/');

        return $this->deleteOldFiles(Storage::disk((string) $diskName), $directory, $deadline);
    }

    private function deleteOldFiles(Filesystem $disk, string $directory, float $deadline): int
    {
        if (! $disk->exists($directory)) {
            return 0;
        }

        $threshold = now()->subHours(self::TEMP_HOURS)->getTimestamp();
        $deleted = 0;

        foreach ($disk->allFiles($directory) as $path) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                if ($disk->lastModified($path) < $threshold && $disk->delete($path)) {
                    $deleted++;
                }
            } catch (Throwable) {
                // The file vanished between the listing and the check (e.g. removed by Livewire itself): skip it.
                continue;
            }
        }

        return $deleted;
    }
}
