<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\SegmentException;
use App\Services\Marketing\MarketingFeatures;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentPreview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * SG-07: the preview count of a large base.
 */
class CountSegmentPreview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    public function __construct(public readonly int $userId, public readonly string $key, public readonly array $conditions) {}

    public function handle(SegmentPreview $preview, MarketingFeatures $features): void
    {
        if (! $features->segments()) {
            return;
        }

        try {
            $preview->count($this->userId, $this->key, SegmentConditions::fromArray($this->conditions));
        } catch (SegmentException) {
            $preview->fail($this->userId, $this->key);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(SegmentPreview::class)->fail($this->userId, $this->key);
    }
}
