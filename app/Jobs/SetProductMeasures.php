<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Services\Delivery\MeasureWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * WD-08: one batch of the bulk action «Задать вес и габариты». Writing the same values twice changes nothing. The acting
 * user is passed explicitly and the right is checked again when the job runs.
 */
class SetProductMeasures implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 40;

    /**
     * @param  list<int>  $productIds
     * @param  array<string, int>  $values
     */
    public function __construct(
        public array $productIds,
        public array $values,
        public int $userId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(MeasureWriter $writer): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        try {
            $writer->write($this->productIds, $this->values, $user);
        } catch (AuthorizationException) {
            // The right or the feature was taken away meanwhile: nothing to do.
        }
    }
}
