<?php

declare(strict_types=1);

/**
 * Child process of ParallelReviewsMysqlTest, in its own database connection.
 * Usage: php review_worker.php <reviewId> <userId> (publishes a review) | sweep <timestamp> (prints the orders claimed).
 */

use App\Models\Review;
use App\Models\User;
use App\Services\Reviews\ReviewModeration;
use App\Services\Reviews\ReviewRequests;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argv[1] === 'sweep') {
    Carbon::setTestNow(Carbon::createFromTimestamp((int) $argv[2], (string) config('app.timezone')));
    echo app(ReviewRequests::class)->sweep();

    exit;
}

app(ReviewModeration::class)->publish(Review::query()->findOrFail((int) $argv[1]), User::query()->findOrFail((int) $argv[2]));

echo 'OK';
