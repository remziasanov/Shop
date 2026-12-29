<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ExchangeOrdersSchedule;
use App\Services\Automation\AutomationNotices;
use App\Services\Integrations\Exchange\ExchangeMaintenance;
use App\Services\Integrations\Exchange\ExchangeOrdersExports;
use App\Services\Integrations\Webhooks\WebhookMaintenance;
use App\Settings\IntegrationSettings;
use Illuminate\Console\Command;

/**
 * NF-175: the ten-minute round of the integrations. It only queues work, with a budget of 20 seconds, and asks the
 * database nothing while no integration was ever switched on.
 */
class IntegrationsCommand extends Command
{
    public const BUDGET_SECONDS = 20;

    protected $signature = 'shop:integrations';

    protected $description = 'Sweep webhook deliveries and other integration work (TZ section 8, NF-175)';

    public function handle(IntegrationSettings $settings, WebhookMaintenance $webhooks, ExchangeMaintenance $exchange, ExchangeOrdersExports $orders, AutomationNotices $notices): int
    {
        if (! ($settings->webhooks_seen || $settings->api_seen || $settings->exchange_seen || $settings->automation_seen)) {
            $this->line(__('integrations.command.off'));

            return self::SUCCESS;
        }

        $deadline = microtime(true) + self::BUDGET_SECONDS;

        if ($settings->webhooks_seen) {
            $summary = $webhooks->sweep($deadline);
            $this->line(__('integrations.command.webhooks', $summary));
        }

        // IX-06: the sources that are due; nothing while the automatic import is off.
        if ($settings->exchange_enabled && $settings->exchange_import_enabled) {
            $this->line(__('integrations.command.exchange', ['queued' => $exchange->queueDue()]));
        }

        // IX-09: the order export into the folder, when it is due.
        if ($settings->exchange_enabled && $settings->exchange_orders_enabled && $settings->exchange_orders_schedule !== ExchangeOrdersSchedule::Off) {
            $this->line(__('integrations.command.exchange_orders', ['queued' => (int) $orders->queueDue()]));
        }

        // AR-06: the collected «low stock» notices and the «ещё N» of the limits.
        if ($settings->automation_enabled) {
            $this->line(__('integrations.command.automation', ['digests' => $notices->flushLowStock($deadline), 'summaries' => $notices->flushLimits()]));
        }

        return self::SUCCESS;
    }
}
