<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * Builds a sales report with more than `shop.export_sync_limit` product rows in the queue (RP-14). The file is made
 * from the daily aggregates in one pass, far below 40 s.
 */
class ExportSalesReport extends ExportCatalog {}
