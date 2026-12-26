<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateExpiry;
use App\Services\Certificates\CertificateReminders;
use Illuminate\Console\Command;

/**
 * NF-150: the background work of certificates and points (stage 34). Part 1a: the expiry of certificates.
 */
class LoyaltyCommand extends Command
{
    protected $signature = 'shop:loyalty {--audit : Check every balance against its journal (read only)}';

    protected $description = 'Expire gift certificates (TZ section 8, NF-150)';

    public function handle(CertificateExpiry $expiry, CertificateAudit $audit, CertificateReminders $reminders): int
    {
        if ($this->option('audit')) {
            $result = $audit->all();

            foreach ($result['broken'] as $number) {
                $this->error(__('certificates.command.broken', ['number' => $number]));
            }

            $orders = $audit->allOrders();

            foreach ($orders as $number) {
                $this->error(__('certificates.command.broken_order', ['number' => $number]));
            }

            $this->line(__('certificates.command.audit', ['checked' => $result['checked'], 'broken' => count($result['broken']) + count($orders)]));

            return $result['broken'] === [] && $orders === [] ? self::SUCCESS : self::FAILURE;
        }

        $summary = $expiry->run();
        $reminders->run();

        $this->line($summary['enabled']
            ? __('certificates.command.run', ['expired' => $summary['expired']])
            : __('certificates.command.off'));

        return self::SUCCESS;
    }
}
