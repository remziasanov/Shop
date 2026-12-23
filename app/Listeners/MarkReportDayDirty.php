<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderChangedForReports;
use App\Events\OrderCreated;
use App\Events\OrderItemsChanged;
use App\Events\OrderStatusChanged;
use App\Services\Reports\ReportDirtyDays;
use Throwable;

/**
 * RP-07: a change of a request marks the day it was created on. Never fails the change itself.
 */
final class MarkReportDayDirty
{
    public function __construct(private readonly ReportDirtyDays $days) {}

    public function onOrderChange(OrderChangedForReports|OrderCreated|OrderStatusChanged|OrderItemsChanged $event): void
    {
        try {
            if ($this->days->enabled()) {
                $this->days->markOrder($event->order);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
