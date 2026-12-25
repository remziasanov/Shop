<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * RT-23: a list of returns of more than `shop.export_sync_limit` rows is built in the queue, in chunks.
 */
class ExportReturns extends ExportCatalog {}
