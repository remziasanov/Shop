<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Certificates\CertificateAudit;
use App\Services\Certificates\CertificateExpiry;
use App\Services\Certificates\CertificateReminders;
use App\Services\Loyalty\LoyaltyAudit;
use App\Services\Loyalty\LoyaltyMaintenance;
use App\Services\Loyalty\LoyaltyReminders;
use App\Services\Loyalty\ReferralMaintenance;
use Illuminate\Console\Command;

/**
 * NF-150: the background work of certificates and points (stage 34). The expiry of certificates and of points,
 * the activation of waiting points, the reminders and the invitations.
 */
class LoyaltyCommand extends Command
{
    protected $signature = 'shop:loyalty {--audit : Check every balance against its journal (read only)}';

    protected $description = 'Expire gift certificates and points (TZ section 8, NF-150)';

    public function handle(CertificateExpiry $expiry, CertificateAudit $audit, CertificateReminders $reminders, LoyaltyMaintenance $points, LoyaltyReminders $pointReminders, LoyaltyAudit $pointAudit, ReferralMaintenance $referrals): int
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

            $accounts = $pointAudit->all();

            foreach ($accounts['broken'] as $problem) {
                $this->error(__('loyalty.command.broken', ['what' => $problem]));
            }

            if ($accounts['checked'] > 0) {
                $this->line(__('loyalty.command.audit', ['checked' => $accounts['checked'], 'broken' => count($accounts['broken'])]));
            }

            return $result['broken'] === [] && $orders === [] && $accounts['broken'] === [] ? self::SUCCESS : self::FAILURE;
        }

        // NF-150: one time budget for the whole run.
        $deadline = microtime(true) + CertificateExpiry::BUDGET_SECONDS;
        $summary = $expiry->run($deadline);
        $reminders->run();
        $settled = $points->run($deadline);
        $pointReminders->run();
        $invitations = $referrals->run($deadline);

        if ($invitations['enabled']) {
            $this->line(__('loyalty.command.referrals', ['rewarded' => $invitations['rewarded'], 'expired' => $invitations['expired']]));
        }

        if ($settled['enabled']) {
            $this->line(__('loyalty.command.run', ['settled' => $settled['settled']]));
        }

        $this->line($summary['enabled']
            ? __('certificates.command.run', ['expired' => $summary['expired']])
            : __('certificates.command.off'));

        return self::SUCCESS;
    }
}
