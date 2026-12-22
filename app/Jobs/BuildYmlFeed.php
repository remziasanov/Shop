<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Feeds\YmlFeedBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One link of the YML feed build chain (FD-08, D-228): reads products for up to {@see YmlFeedBuilder::STEP_SECONDS}
 * seconds and queues the next one with the cursor; the last one (cursor {@see YmlFeedBuilder::PUBLISH}) publishes the
 * file. An exception fails the build and the published file stays.
 */
class BuildYmlFeed implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public string $run, public int $cursor = 0) {}

    public function handle(YmlFeedBuilder $builder): void
    {
        try {
            if ($this->cursor === YmlFeedBuilder::PUBLISH) {
                $builder->finish($this->run);
                $pending = $builder->pullPending();

                if ($pending !== null) {
                    $builder->request($pending);
                }

                return;
            }

            $next = $builder->step($this->run, $this->cursor, microtime(true) + YmlFeedBuilder::STEP_SECONDS);

            if ($builder->running()?->run === $this->run) {
                self::dispatch($this->run, $next ?? YmlFeedBuilder::PUBLISH);
            }
        } catch (Throwable $e) {
            $builder->fail($this->run, $e);
            report($e);
        }
    }

    public function failed(Throwable $e): void
    {
        app(YmlFeedBuilder::class)->fail($this->run, $e);
    }
}
