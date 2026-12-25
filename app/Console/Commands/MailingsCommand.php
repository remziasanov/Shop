<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Marketing\MarketingDispatcher;
use Illuminate\Console\Command;

class MailingsCommand extends Command
{
    protected $signature = 'shop:mailings';

    protected $description = 'Queue advertising messages within the sending limits (TZ 41.3)';

    public function handle(MarketingDispatcher $dispatcher): int
    {
        $this->line(__('reengagement.command.queued', ['count' => $dispatcher->run()]));

        return self::SUCCESS;
    }
}
