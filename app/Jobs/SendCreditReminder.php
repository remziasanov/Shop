<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Mail\CreditReminderMail;
use App\Models\Customer;
use App\Models\Order;
use App\Services\B2b\Credit\CreditReminders;
use App\Services\B2b\Credit\CreditService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Orders\PaymentSummary;
use App\Services\Pricing\ContractPrices;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\B2bSettings;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * CR-06: one service message about one order to one recipient: a letter and, when linked, a Telegram message. The
 * state is read again when the job runs.
 */
class SendCreditReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $orderId, public readonly int $customerId, public readonly string $kind)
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

    public function handle(CreditService $credit, CustomerTelegramNotifier $telegram): void
    {
        if (! $credit->enabled() || ! app(B2bSettings::class)->credit_reminders) {
            return;
        }

        $order = Order::query()->find($this->orderId);
        $customer = Customer::query()->find($this->customerId);

        if ($order === null || $customer === null || $customer->anonymized_at !== null || $order->credit_account_id === null
            || $order->status === OrderStatus::Cancelled || $order->payment_due_at === null) {
            return;
        }

        // CO-04: a member removed from the company meanwhile is not told about its order. A queue worker keeps the
        // memberships read by an earlier job of the same run, so they are read again.
        if ($order->customer_company_id !== null) {
            $access = app(CompanyAccess::class);
            $access->flush();

            if (! $access->canSeeOrder($customer, $order)) {
                return;
            }
        }

        $due = PaymentSummary::of($order)->remaining();
        $late = $order->payment_due_at->toDateString() < ContractPrices::today();

        // Paid meanwhile, or the date was moved since the job was queued.
        if ($due <= 0 || $late !== ($this->kind === CreditReminders::OVERDUE)) {
            return;
        }

        $params = ['number' => $order->number, 'amount' => Money::format($due), 'date' => $order->payment_due_at->format('d.m.Y')];
        $subject = __('b2b.credit.reminder.'.$this->kind.'_subject', $params);
        $body = __('b2b.credit.reminder.'.$this->kind.'_body', $params);

        Mail::to($customer->email)->send(new CreditReminderMail($subject, $body, route('customer.orders.show', $order->uuid)));

        try {
            $telegram->creditReminder(
                $order,
                $order->customer_id === $customer->id ? null : $customer,
                $subject."\n".$body,
                'credit:'.$this->kind.':'.$order->id.':'.$customer->id.':'.$order->payment_due_at->toDateString(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Credit reminder failed', [
            'order' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
