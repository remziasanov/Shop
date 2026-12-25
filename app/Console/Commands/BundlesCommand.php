<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Bundles\BundleReconciler;
use Illuminate\Console\Command;

class BundlesCommand extends Command
{
    protected $signature = 'shop:bundles';

    protected $description = 'Reconcile the availability and price caches of bundles (TZ section 8)';

    public function handle(BundleReconciler $reconciler): int
    {
        $summary = $reconciler->run();

        $this->line($summary['enabled']
            ? __('bundles.command.run', ['checked' => $summary['checked'], 'changed' => $summary['changed']])
            : __('bundles.command.off'));

        return self::SUCCESS;
    }
}
