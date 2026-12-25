<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\StockDocumentStatus;
use App\Mail\OrderReturnCustomerMail;
use App\Models\OrderReturn;
use App\Services\Notifications\MailDeliveryException;
use App\Settings\WarehouseSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * «Возврат по заказу» to the buyer (RT-19), queued after the return is posted. The switches are read again when the job
 * runs; a return cancelled meanwhile sends nothing.
 */
class SendOrderReturnMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $returnId)
    {
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(WarehouseSettings $settings): void
    {
        if (! $settings->returns_enabled || ! $settings->returns_notify_customer) {
            return;
        }

        $return = OrderReturn::query()->with(['order', 'items.orderItem'])->find($this->returnId);
        $order = $return?->order;

        if ($return === null || $order === null || $return->status !== StockDocumentStatus::Posted || $order->trashed() || blank($order->customer_email)) {
            return;
        }

        Mail::to((string) $order->customer_email)->send(new OrderReturnCustomerMail($order, $return, trim($settings->returns_money_text)));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Order return email failed', [
            'return_id' => $this->returnId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
