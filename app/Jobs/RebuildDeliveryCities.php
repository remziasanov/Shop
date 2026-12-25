<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Delivery\CityDirectory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** PP-03: rebuilds `delivery_cities` portion by portion, at most 25 s per job. */
class RebuildDeliveryCities implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 40;

    public function __construct(public string $since, public string $region = '', public string $cityKey = '') {}

    public function handle(CityDirectory $cities): void
    {
        $deadline = microtime(true) + 25;
        $after = [$this->region, $this->cityKey];

        do {
            $next = $cities->rebuild(...$after);

            if ($next === null) {
                $cities->emptyOlder($this->since);

                return;
            }

            $after = $next;
        } while (microtime(true) < $deadline);

        self::dispatch($this->since, ...$after);
    }
}
