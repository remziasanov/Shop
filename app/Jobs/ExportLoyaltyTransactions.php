<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * LP-33: the points operations file built in the queue; same behaviour as the catalog export job.
 */
class ExportLoyaltyTransactions extends ExportCatalog {}
