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
 * file. An exception fails the build and the published file stays. A request held back while this build ran is served
 * after it either way: it asks for newer data (a changed setting or guest access), and it is taken once, so a build that
 * keeps failing is not repeated by itself.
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
                $builder->servePending();

                return;
            }

            $next = $builder->step($this->run, $this->cursor, microtime(true) + YmlFeedBuilder::STEP_SECONDS);

            if ($builder->running()?->run === $this->run) {
                self::dispatch($this->run, $next ?? YmlFeedBuilder::PUBLISH);
            }
        } catch (Throwable $e) {
            $builder->fail($this->run, $e);
            report($e);
            $builder->servePending();
        }
    }

    public function failed(Throwable $e): void
    {
        $builder = app(YmlFeedBuilder::class);
        $builder->fail($this->run, $e);
        $builder->servePending();
    }
}
