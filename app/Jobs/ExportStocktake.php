<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * IV-08: builds a discrepancy report of more than 2000 rows in the queue; the file is streamed in one pass of chunks.
 */
class ExportStocktake extends ExportCatalog {}
