<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Seo\IndexNowClient;
use Illuminate\Console\Command;

class IndexNowCommand extends Command
{
    protected $signature = 'shop:indexnow';

    protected $description = 'Send one batch of changed page addresses to IndexNow (FD-20)';

    public function handle(IndexNowClient $client): int
    {
        $result = $client->send();

        $this->line(__('indexnow.command.'.$result['state'], ['count' => $result['urls'], 'code' => $result['code'] ?? '—']));

        return self::SUCCESS;
    }
}
