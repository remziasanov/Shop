<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\FeedBuildTrigger;
use App\Services\Feeds\YmlFeedBuilder;
use Illuminate\Console\Command;

class FeedCommand extends Command
{
    protected $signature = 'shop:feed {--force : Queue a build now, whatever the period says}';

    protected $description = 'Queue a build of the YML product feed when its period has passed (FD-10)';

    public function handle(YmlFeedBuilder $builder): int
    {
        if (! $builder->enabled()) {
            $this->line(__('feed.command.disabled'));

            return self::SUCCESS;
        }

        $force = (bool) $this->option('force');

        if (! $force && ! $builder->isDue()) {
            $this->line(__('feed.command.not_due'));

            return self::SUCCESS;
        }

        $build = $builder->request($force ? FeedBuildTrigger::Manual : FeedBuildTrigger::Schedule);
        $this->line(__($build === null ? 'feed.command.deferred' : 'feed.command.queued'));

        return self::SUCCESS;
    }
}
