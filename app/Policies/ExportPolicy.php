<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ExportType;
use App\Models\Export;
use App\Models\Stocktake;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Export\ExportManager;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\StocktakeService;
use App\Settings\WarehouseSettings;

/**
 * Exports (TZ 6.13, 25.4): `exports.view` opens the journal, `exports.create` starts a catalog export. A file is
 * available to its owner and to administrators; the owner of a request export needs only `orders.export`.
 */
class ExportPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'exports.view');
    }

    public function view(User $user, Export $export): bool
    {
        // GC-30: a file with certificate codes: the holders of `reveal` and the author of the batch, nobody else.
        if ($export->type->holdsCertificateCodes()) {
            return app(ExportManager::class)->mayExportBatch($user, (int) ($export->params['batch_id'] ?? 0));
        }

        // LP-33: the points operations need their right, whoever made the file.
        if ($export->type === ExportType::LoyaltyTransactions
            && (! $this->allows($user, 'loyalty.export') || ! app(LoyaltyFeatures::class)->enabled())) {
            return false;
        }

        // GC-34: the list of certificates needs its right, whoever made it.
        if ($export->type === ExportType::Certificates
            && (! $this->allows($user, 'gift_certificates.export') || ! app(CertificateFeatures::class)->sectionVisible())) {
            return false;
        }

        // NF-82, NF-85: a sales report holds staff names, so it needs `reports.view` to be opened, and with cost and
        // margin also `reports.margin`, whoever made it.
        if ($export->type === ExportType::SalesReport
            && (! $this->allows($user, 'reports.view') || (($export->params['margin'] ?? false) === true && ! $this->allows($user, 'reports.margin')))) {
            return false;
        }

        // CP-08: a price list file needs `price_lists.view`, whoever made it.
        if ($export->type === ExportType::ContractPriceList && ! $this->allows($user, 'price_lists.view')) {
            return false;
        }

        // RV-30: a file of reviews needs `reviews.view`, whoever made it.
        if ($export->type === ExportType::Reviews && ! $this->allows($user, 'reviews.view')) {
            return false;
        }

        // SJ-10, SJ-17: a file of the stock journal needs the switch and `stock_movements.view`, whoever made it.
        if ($export->type === ExportType::StockMovements
            && (! app(WarehouseSettings::class)->journal_enabled || ! $this->allows($user, 'stock_movements.view'))) {
            return false;
        }

        // RT-23: a list of returns needs the switch, `orders.export` and `returns.view`, whoever made it.
        if ($export->type === ExportType::Returns
            && (! app(WarehouseSettings::class)->returns_enabled || ! $this->allows($user, 'orders.export') || ! $this->allows($user, 'returns.view'))) {
            return false;
        }

        // IV-06, IV-08: a discrepancy report needs `stocktakes.view`, and while a blind stocktake is open also the right to post.
        if ($export->type === ExportType::Stocktake) {
            $stocktake = Stocktake::query()->find((int) ($export->params['stocktake_id'] ?? 0));

            if (! app(WarehouseSettings::class)->stocktaking_enabled
                || ! $this->allows($user, 'stocktakes.view')
                || ($stocktake !== null && ! app(StocktakeService::class)->mayReadBook($user, $stocktake))) {
                return false;
            }
        }

        // SG-09: contacts need the switch, `segments.export` and `customers.view`, whoever made the file.
        if ($export->type === ExportType::SegmentCustomers && ! app(ExportManager::class)->mayExportSegment($user)) {
            return false;
        }

        if (app(PermissionService::class)->isAdministrator($user)) {
            return $this->allows($user, 'exports.view');
        }

        if ($export->user_id !== $user->id) {
            return false;
        }

        return $this->allows($user, 'exports.view')
            || (in_array($export->type, [ExportType::Orders, ExportType::OrdersCommerceMl], true) && $this->allows($user, 'orders.export'))
            || ($export->type === ExportType::PromoBatch && $this->allows($user, 'promo_codes.generate'))
            || ($export->type === ExportType::SalesReport && $this->allows($user, 'reports.export'))
            || ($export->type === ExportType::Reviews && $this->allows($user, 'reviews.export'))
            || ($export->type === ExportType::StockMovements && $this->allows($user, 'stock_movements.export'))
            || $export->type === ExportType::Certificates
            || $export->type === ExportType::LoyaltyTransactions
            // The view rights are checked above.
            || $export->type === ExportType::ContractPriceList
            || $export->type === ExportType::Stocktake || $export->type === ExportType::Returns || $export->type === ExportType::SegmentCustomers;
    }

    public function download(User $user, Export $export): bool
    {
        return $this->view($user, $export) && ! app(ExportManager::class)->codeFileExpired($export);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'exports.create');
    }

    public function update(User $user, Export $export): bool
    {
        return false;
    }

    public function delete(User $user, Export $export): bool
    {
        return false;
    }
}
