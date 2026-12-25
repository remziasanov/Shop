<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Marketing\Reengagement;
use Illuminate\Console\Command;

class ReengageCommand extends Command
{
    protected $signature = 'shop:reengage';

    protected $description = 'Plan abandoned cart reminders and trigger chains, link orders to messages (TZ 41.4, 41.5)';

    public function handle(Reengagement $reengagement): int
    {
        $this->line(__('reengagement.command.reengaged', $reengagement->run()));

        return self::SUCCESS;
    }
}
