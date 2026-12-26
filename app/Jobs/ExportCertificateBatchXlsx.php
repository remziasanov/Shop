<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * GC-30, GC-34: a certificate file built in the queue; same behaviour as the catalog export job.
 */
class ExportCertificateBatchXlsx extends ExportCatalog {}
