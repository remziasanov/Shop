<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * CP-08: builds a large price list file in the queue, read in chunks of 500 rows (at most 5000 rows).
 */
class ExportPriceList extends ExportCatalog {}
