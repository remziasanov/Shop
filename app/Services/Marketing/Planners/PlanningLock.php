<?php

declare(strict_types=1);

namespace App\Services\Marketing\Planners;

use App\Settings\ReengagementSettings;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One planner batch at a time (NF-119): two runs never share the frequency cap or the daily limit. A settings row is the
 * mutex (MySQL; SQLite has one writer anyway), locked before anything is read, so the counts see the last commit.
 */
final class PlanningLock
{
    /**
     * @template T
     *
     * @param  Closure(): T  $batch
     * @return T
     */
    public function run(Closure $batch): mixed
    {
        return DB::transaction(function () use ($batch): mixed {
            DB::table('settings')->where('group', ReengagementSettings::group())->where('name', 'customer_interval_days')->lockForUpdate()->first();

            return $batch();
        });
    }
}
