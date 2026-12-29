<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Import;
use App\Services\Import\ImportRunner;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Integrations\Exchange\ExchangeSafeguards;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * IX-06: the safeguards of an analyzed automatic import, then its start or «Ждёт решения».
 */
class CheckExchangeImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public int $importId) {}

    public function handle(ExchangeImports $imports, ExchangeSafeguards $safeguards, ImportRunner $runner): void
    {
        $import = Import::query()->find($this->importId);

        if ($import !== null) {
            $imports->decide($import, $safeguards, $runner);
        }
    }

    /**
     * Fail closed: an import whose checks did not end is not applied.
     */
    public function failed(?Throwable $exception): void
    {
        $import = Import::query()->find($this->importId);

        if ($import !== null && $exception !== null) {
            app(ImportRunner::class)->fail($import, $exception);
        }
    }
}
