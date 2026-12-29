<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * NF-179: the rollback of stage 36 is refused before anything is dropped or deleted while the data does not fit the old
 * schema. Every migration of the stage that is rolled back before that schema change calls it first.
 */
final class Stage36RollbackGuard
{
    public static function assertAllowed(): void
    {
        if (DB::table('customer_companies')->whereNull('customer_id')->exists()
            || DB::table('customer_companies')->select('customer_id')->groupBy('customer_id')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Cannot roll back stage 36: customer_companies has companies without a customer or several companies of one customer. Leave one company per customer (and remove the ownerless ones) first.');
        }
    }
}
