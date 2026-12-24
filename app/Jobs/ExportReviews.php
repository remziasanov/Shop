<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * Builds a large review export in the background (RV-30, EX-03): one streaming pass in chunks by id.
 */
class ExportReviews extends ExportCatalog {}
