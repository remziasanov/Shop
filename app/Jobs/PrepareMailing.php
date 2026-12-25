<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Marketing\Mailings\MailingPreparer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * ML-16: one step of the preparation of a mailing, up to 25 s; it queues its continuation. A step that dies is picked up
 * by `shop:mailings`.
 */
class PrepareMailing implements ShouldQueue
{
    use Queueable;

    public const STEP_SECONDS = 25;

    public int $tries = 1;

    public int $timeout = 40;

    public function __construct(public readonly int $mailingId, public readonly string $token) {}

    public function handle(MailingPreparer $preparer): void
    {
        $delay = $preparer->step($this->mailingId, $this->token, microtime(true) + self::STEP_SECONDS);

        if ($delay !== null) {
            self::dispatch($this->mailingId, $this->token)->delay($delay > 0 ? now()->addSeconds($delay) : null);
        }
    }
}
