<?php

declare(strict_types=1);

/**
 * Child process of ParallelReviewsMysqlTest: publishes one review in its own database connection.
 * Usage: php review_worker.php <reviewId> <userId>.
 */

use App\Models\Review;
use App\Models\User;
use App\Services\Reviews\ReviewModeration;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

app(ReviewModeration::class)->publish(Review::query()->findOrFail((int) $argv[1]), User::query()->findOrFail((int) $argv[2]));

echo 'OK';
