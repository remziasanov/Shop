<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\CreditAccount;
use App\Models\Customer;

/**
 * NF-182: the terms of deferred payment of the demo wholesale customer, to look at once the feature is switched on. No
 * switch is turned on. The account is found by the demo address, so `--fresh` removes only it.
 */
final class DemoCreditSeeder
{
    public const LIMIT = '300000.00';

    public const TERM_DAYS = 14;

    public function run(): void
    {
        $customer = Customer::query()->where('email', DemoContractSeeder::EMAIL)->first();

        if ($customer === null || CreditAccount::query()->where('customer_id', $customer->id)->exists()) {
            return;
        }

        (new CreditAccount)->forceFill([
            'customer_id' => $customer->id,
            'credit_limit' => self::LIMIT,
            'term_days' => self::TERM_DAYS,
            'is_active' => true,
        ])->save();
    }

    public function fresh(): void
    {
        CreditAccount::query()->whereIn('customer_id', Customer::query()->where('email', DemoContractSeeder::EMAIL)->select('id'))->delete();
    }
}
