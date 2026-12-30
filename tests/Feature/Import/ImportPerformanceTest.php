<?php

declare(strict_types=1);

use App\Enums\ImportStatus;
use App\Jobs\ProcessImportChunk;
use App\Jobs\ProcessImportPhotos;
use App\Models\Product;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;
use Tests\Support\ImportHarness;

// IM-15: 10 000 rows without photos in well under 10 minutes and within 128 MB. The bound here is half of that, 300 s:
// ~35 s locally on SQLite, but a shared CI runner on MySQL took 125 s once the stock journal (stage 29) was written too.
// The bound is on the CPU time of this process, which leaves out waiting for a processor on a loaded machine; the wall time,
// which also counts the database server, is bounded only when the test is not one of several parallel workers.
it('imports 10 000 rows through processNext within time and memory limits', function () {
    Storage::fake('local');
    Queue::fake([ProcessImportChunk::class, ProcessImportPhotos::class]);

    $rows = [['Артикул', 'Название', 'Категория', 'Цена', 'Остаток', 'Бренд', 'Х: Цвет']];
    for ($i = 1; $i <= 10000; $i++) {
        $rows[] = ['P-'.$i, 'Товар '.$i, 'Каталог / Раздел '.($i % 10).' / Группа '.($i % 7), (string) (100 + $i).',50', (string) ($i % 30), 'Бренд '.($i % 5), 'Цвет '.($i % 4)];
    }
    $path = ImportFiles::csv($rows);
    unset($rows);

    $cpu = function (): float {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    };
    $started = microtime(true);
    $cpuStarted = $cpu();

    $import = ImportHarness::analyzed($path);
    $analyzed = microtime(true) - $started;

    // Peak of the processing loop only: reset right before it, compare with the usage at that moment (PHP 8.2+),
    // so memory taken by earlier tests of the same process does not count.
    memory_reset_peak_usage();
    $memoryBefore = memory_get_usage();
    $import = ImportHarness::run($import, 5000);

    $elapsed = microtime(true) - $started;
    $busy = $cpu() - $cpuStarted;
    $peakMb = (memory_get_peak_usage() - $memoryBefore) / 1048576;

    fwrite(STDERR, sprintf("\n[IM-15] 10000 rows: analysis %.1fs, total %.1fs (CPU %.1fs), peak memory growth during processing %.0f MB\n", $analyzed, $elapsed, $busy, $peakMb));

    expect($import->status)->toBe(ImportStatus::Completed)
        ->and($import->created_count)->toBe(10000)
        ->and(Product::count())->toBe(10000)
        ->and($busy)->toBeLessThan(300)
        // Paratest numbers its workers in TEST_TOKEN.
        ->and(isset($_SERVER['TEST_TOKEN']) ? 0.0 : $elapsed)->toBeLessThan(300)
        ->and($peakMb)->toBeLessThan(64);
})->group('slow');
