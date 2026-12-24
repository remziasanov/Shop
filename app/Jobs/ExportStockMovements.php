<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Services\Export\ExportManager;
use App\Services\Export\StockMovementsExporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A large export of the stock journal (SJ-15): rows are collected in steps of at most 20 s, each step queues the next;
 * the last one writes the workbook. Every job stays under 40 s.
 */
class ExportStockMovements implements ShouldQueue
{
    use Queueable;

    public const STEP_SECONDS = 20;

    /** Time after which the workbook is written by a job of its own. */
    private const WRITE_HERE_SECONDS = 5;

    public int $tries = 1;

    public int $timeout = 40;

    /**
     * @param  int|null  $cursor  null: the first step
     * @param  bool  $write  true: the rows are collected, write the file
     */
    public function __construct(public readonly int $exportId, public readonly ?int $cursor = null, public readonly bool $write = false) {}

    public function handle(StockMovementsExporter $exporter, ExportManager $manager): void
    {
        $export = Export::query()->find($this->exportId);

        if ($export === null || $export->status === ExportStatus::Completed || $export->status === ExportStatus::Failed) {
            return;
        }

        $started = microtime(true);
        $disk = Storage::disk(ExportManager::DISK);
        $disk->makeDirectory('exports/'.$export->id);
        $lines = $disk->path($this->lines($export->id));
        $params = $export->params ?? [];
        $cursor = $this->cursor;

        if (! $this->write) {
            if ($cursor === null) {
                $export->update(['status' => ExportStatus::Processing, 'failure_message' => null]);
                @unlink($lines);
                $cursor = $exporter->firstCursor($params);
            }

            $next = $exporter->step($params, $lines, $cursor, $started + self::STEP_SECONDS);

            if ($next !== null) {
                self::dispatch($export->id, $next);

                return;
            }

            if (microtime(true) - $started > self::WRITE_HERE_SECONDS) {
                self::dispatch($export->id, $cursor, true);

                return;
            }
        }

        $relative = 'exports/'.$export->id.'/stock_movements-'.now()->format('Ymd-His').'.xlsx';
        $rows = $exporter->write($lines, $disk->path($relative));
        $disk->delete($this->lines($export->id));
        $manager->complete($export, $relative, $rows);
    }

    public function failed(Throwable $exception): void
    {
        $export = Export::query()->find($this->exportId);

        if ($export !== null && $export->status !== ExportStatus::Failed && $export->status !== ExportStatus::Completed) {
            Storage::disk(ExportManager::DISK)->delete($this->lines($export->id));
            app(ExportManager::class)->markFailed($export, $exception->getMessage());
        }
    }

    private function lines(int $id): string
    {
        return 'exports/'.$id.'/rows.jsonl';
    }
}
