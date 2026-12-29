<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Mail\CompanyOrderMail;
use App\Models\CompanyMember;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Notifications\MailDeliveryException;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * CO-11: a letter to every manager who asked for it about an order a buyer placed for the company. The job carries the
 * order id; recipients are chosen when it runs.
 */
class SendCompanyOrderNotices implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $orderId, public readonly ?int $memberId = null) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(CompanyAccess $access): void
    {
        $order = Order::query()->with(['customer', 'customerCompany'])->find($this->orderId);

        if ($order === null || $order->customerCompany === null || $order->customer_id === null || ! $access->enabled()) {
            return;
        }

        $isBuyer = CompanyMember::query()->where('customer_company_id', $order->customer_company_id)
            ->where('customer_id', $order->customer_id)->where('role', CompanyRole::Buyer->value)->exists();

        if (! $isBuyer) {
            return;
        }

        $owners = CompanyMember::query()->where('customer_company_id', $order->customer_company_id)
            ->where('role', CompanyRole::Owner->value)->where('status', CompanyMemberStatus::Active->value)
            ->where('notify_on_orders', true)->when($this->memberId !== null, fn ($query) => $query->whereKey($this->memberId))
            ->with('customer')->orderBy('id')->get();

        foreach ($owners as $owner) {
            if ($owner->customer === null || $owner->customer->id === $order->customer_id || $owner->customer->anonymized_at !== null) {
                continue;
            }

            // One job per manager, so that a failure repeats one letter only.
            if ($this->memberId === null) {
                self::dispatch($order->id, $owner->id);

                continue;
            }

            Mail::to($owner->customer->email)->send(new CompanyOrderMail(
                $order->number,
                $order->customerCompany->name,
                (string) ($order->customer->name ?? ''),
                $order->total === null ? '' : Money::format(Money::fromRubles($order->total)),
                route('customer.orders.show', $order->uuid),
            ));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Company order notice failed', [
            'order' => $this->orderId,
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
