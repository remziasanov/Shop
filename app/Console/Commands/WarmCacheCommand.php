<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\MiniApp\MiniAppConfig;
use Illuminate\Console\Command;
use Throwable;

/**
 * Refills the cache keys that `optimize:clear` (every deploy) empties and that a storefront page would otherwise
 * recompute on its first hit. Registered to run with `php artisan optimize`. It never fails a deploy: the database or
 * the settings may be unavailable (first install, migrations pending), so a problem is a warning and the exit code is 0.
 */
class WarmCacheCommand extends Command
{
    protected $signature = 'shop:warm-cache';

    protected $description = 'Прогреть кэш сайта после выкладки (ссылка «Открыть в Telegram»)';

    public function handle(MiniAppConfig $miniApp): int
    {
        try {
            $miniApp->rememberSiteLinkBase();
        } catch (Throwable $e) {
            $this->warn(__('system.warm_cache.failed', ['reason' => class_basename($e)]));

            return self::SUCCESS;
        }

        $this->info(__('system.warm_cache.done'));

        return self::SUCCESS;
    }
}
