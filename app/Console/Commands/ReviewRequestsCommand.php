<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Reviews\ReviewRequests;
use Illuminate\Console\Command;

/**
 * RV-28: queues the «rate your purchase» reminders, hourly from 10:00 to 20:00. Ends at once while they are off.
 */
class ReviewRequestsCommand extends Command
{
    protected $signature = 'shop:review-requests';

    protected $description = 'Queue the reminders to rate completed orders (RV-28)';

    public function handle(ReviewRequests $requests): int
    {
        $this->line(__('reviews.command.queued', ['count' => $requests->sweep()]));

        return self::SUCCESS;
    }
}
