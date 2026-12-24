<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Content\ContentRunner;
use Illuminate\Console\Command;

class ContentCommand extends Command
{
    protected $signature = 'shop:content';

    protected $description = 'Announce scheduled articles and collection periods, warm collection numbers (TZ section 8)';

    public function handle(ContentRunner $runner): int
    {
        $summary = $runner->run();

        $this->line($summary['enabled']
            ? __('content.run', ['articles' => $summary['articles'], 'collections' => $summary['collections'], 'warmed' => $summary['warmed']])
            : __('content.off'));

        return self::SUCCESS;
    }
}
