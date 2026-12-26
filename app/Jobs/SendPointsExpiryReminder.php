<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CustomerNotificationType;
use App\Mail\PointsExpiringMail;
use App\Models\Customer;
use App\Services\Customers\CustomerNotificationService;
use App\Services\Loyalty\LoyaltyCabinet;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Loyalty\LoyaltyReminders;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Telegram\CustomerTelegramNotifier;
use App\Settings\LoyaltySettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * LP-26: the reminder of one customer: e-mail, cabinet notice and Telegram. The state is read again when the job runs.
 */
class SendPointsExpiryReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $customerId)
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

    public function handle(
        LoyaltyFeatures $features,
        LoyaltySettings $settings,
        LoyaltyCabinet $cabinet,
        LoyaltyPayments $payments,
        CustomerNotificationService $notifications,
        CustomerTelegramNotifier $telegram,
        LoyaltyReminders $reminders,
    ): void {
        $customer = Customer::query()->find($this->customerId);

        if ($customer === null || ! $features->enabled() || ! $settings->points_expiry_reminder
            || ! $customer->loyalty_notices || ! LoyaltyFeatures::mayTakePart($customer)
            // Spent, extended or out of the window since the job was queued.
            || ! $reminders->stillDue($customer->id)) {
            return;
        }

        $dates = $cabinet->dates($customer);
        $account = $payments->view($customer->id);

        if ($dates['expires'] <= 0 || $dates['expires_at'] === null || $account['balance'] + $account['pending'] <= 0) {
            return;
        }

        $text = __('loyalty.reminder.text', [
            'balance' => $account['balance'] + $account['pending'],
            'expiring' => $dates['expires'],
            'date' => $dates['expires_at']->format('d.m.Y'),
        ]);
        $key = 'points-expiring:'.$dates['expires_at']->format('Y-m-d');

        $notifications->notify($customer, CustomerNotificationType::LoyaltyPoints, __('loyalty.reminder.title'), $text, route('customer.bonuses', [], false), $key);

        try {
            $telegram->pointsExpiring($customer, $text, $key.':'.$customer->id);
        } catch (Throwable $e) {
            report($e);
        }

        if (filled($customer->email)) {
            Mail::to($customer->email)->send(new PointsExpiringMail($account['balance'] + $account['pending'], $dates['expires'], $dates['expires_at']->format('d.m.Y')));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Points reminder failed', [
            'customer_id' => $this->customerId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
