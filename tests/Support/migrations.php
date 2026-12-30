<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * The `--step` count that rolls back every migration from `$first` on, whatever later migrations exist. Under
 * `RefreshDatabase` all migrations run in one batch, so `migrate:rollback --step` undoes them newest name first.
 */
function migrationStepsFrom(string $first): int
{
    return DB::table('migrations')->where('migration', '>=', $first)->count();
}
