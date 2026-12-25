<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * SG-09: an export of more than `shop.export_sync_limit` customers is built in the queue, read in chunks of 1000.
 */
class ExportSegmentCustomers extends ExportCatalog {}
