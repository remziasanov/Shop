<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\B2b\Credit\CreditReminders;
use App\Services\B2b\PriceLists\PriceListExpiry;
use App\Services\Integrations\Api\ApiTokenExpiry;
use Illuminate\Console\Command;

/**
 * NF-175: the daily notices of stage 36. Every step only queues work (batches of 200) and asks the database nothing
 * while its function was never switched on. Later parts add their steps to {@see steps()}.
 */
class B2bCommand extends Command
{
    protected $signature = 'shop:b2b';

    protected $description = 'Daily notices: expiring API tokens and price lists, deferred payment reminders (TZ section 8, NF-175)';

    public function handle(): int
    {
        foreach ($this->steps() as $key => $step) {
            $this->line(__($key === 'tokens' ? 'api.command.tokens' : 'b2b.command.'.$key, ['count' => $step()]));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, callable(): int>
     */
    private function steps(): array
    {
        return [
            'tokens' => fn (): int => app(ApiTokenExpiry::class)->notify(),
            'price_lists' => fn (): int => app(PriceListExpiry::class)->notify(),
            'credit_reminders' => fn (): int => app(CreditReminders::class)->remind(),
            'credit_digest' => fn (): int => app(CreditReminders::class)->digest(),
        ];
    }
}
