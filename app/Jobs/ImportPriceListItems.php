<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ImportFileException;
use App\Services\B2b\PriceLists\PriceListImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * CP-08: one step of the import of a price list file; the next step is a new job (NF-175).
 */
class ImportPriceListItems implements ShouldQueue
{
    use Queueable;

    public const STEP_SECONDS = 25;

    public int $timeout = 40;

    public int $tries = 3;

    /**
     * @param  array{cursor: int, started: string, changed: int, unchanged: int, errors: int, missing: list<string>, missing_count: int, limit: bool}  $state
     */
    public function __construct(
        public readonly int $priceListId,
        public readonly int $userId,
        public readonly string $path,
        public readonly string $mode,
        public readonly array $state,
    ) {}

    public function handle(PriceListImporter $importer): void
    {
        try {
            $next = $importer->step($this->priceListId, $this->userId, $this->path, $this->mode, $this->state, microtime(true) + self::STEP_SECONDS);
        } catch (ImportFileException $e) {
            // The file itself is bad: retrying would not help.
            $importer->abort($this->userId, $this->path, $e->getMessage());

            return;
        }

        if ($next !== null) {
            self::dispatch($this->priceListId, $this->userId, $this->path, $this->mode, $next);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(PriceListImporter::class)->abort($this->userId, $this->path, $exception?->getMessage() ?? __('b2b.price_lists.import.failed'));
    }
}
