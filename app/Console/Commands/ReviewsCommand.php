<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\CatalogVersion;
use App\Services\Reviews\ReviewRatings;
use Illuminate\Console\Command;

/**
 * RV-15: `shop:reviews --recount`, a manual safety net for the rating columns of all products.
 */
class ReviewsCommand extends Command
{
    protected $signature = 'shop:reviews {--recount : Recalculate the rating of every product}';

    protected $description = 'Review maintenance (RV-15)';

    public function handle(ReviewRatings $ratings): int
    {
        if (! $this->option('recount')) {
            $this->line(__('reviews.command.usage'));

            return self::SUCCESS;
        }

        $count = $ratings->recountAll();
        CatalogVersion::bump();
        $this->line(__('reviews.command.recounted', ['count' => $count]));

        return self::SUCCESS;
    }
}
