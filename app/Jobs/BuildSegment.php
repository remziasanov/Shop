<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Segments\SegmentBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * SG-05: one step of a segment build, up to 25 s; it queues its continuation.
 */
class BuildSegment implements ShouldQueue
{
    use Queueable;

    public const STEP_SECONDS = 25;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public readonly int $segmentId, public readonly string $token, public readonly int $afterId = 0) {}

    public function handle(SegmentBuilder $builder): void
    {
        $next = $builder->step($this->segmentId, $this->token, $this->afterId, microtime(true) + self::STEP_SECONDS);

        if ($next !== null) {
            self::dispatch($this->segmentId, $this->token, $next);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(SegmentBuilder::class)->fail($this->segmentId, $this->token);
    }
}
