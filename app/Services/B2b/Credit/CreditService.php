<?php

declare(strict_types=1);

namespace App\Services\B2b\Credit;

use App\Enums\AuditAction;
use App\Enums\CreditDueFrom;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Exceptions\SalesException;
use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Certificates\CertificatePayments;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Orders\PaymentSummary;
use App\Services\Sales\PaymentOption;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\B2bSettings;
use App\Settings\GeneralSettings;
use App\Settings\OrderDeskSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CR-01…CR-05: the deferred payment of orders. The method is not a configured one: it has its own code and exists only
 * for a buyer with active terms. Every limit check runs under a lock of the `credit_accounts` row, the last lock of the
 * checkout and of the editor (NF-180). Any doubt refuses (NF-177).
 */
final class CreditService
{
    /** The code of the method; configured codes are slugs, so it cannot collide with one. */
    public const KEY = '@credit';

    /** @var array<string, CreditAccount|null>|null unlocked lookups, kept only inside {@see rememberingAccount()} */
    private ?array $remembered = null;

    public function __construct(private readonly CreditDebt $debt) {}

    /**
     * NF-176: inside `$work` the terms of the buyer are looked up once; the check under lock reads them again.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function rememberingAccount(Closure $work): mixed
    {
        $outer = $this->remembered;
        $this->remembered ??= [];

        try {
            return $work();
        } finally {
            $this->remembered = $outer;
        }
    }

    /**
     * CR-01. The first question is answered by the general settings every storefront page loads anyway (NF-176).
     */
    public function enabled(): bool
    {
        return app(GeneralSettings::class)->credit_storefront
            && app(B2bSettings::class)->credit_enabled
            && app(OrderDeskSettings::class)->payments_enabled;
    }

    /**
     * The owner of a credit account as a row to lock: a company or a customer.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function owner(?int $companyId, ?int $customerId): ?array
    {
        return match (true) {
            $companyId !== null => ['customer_companies', $companyId],
            $customerId !== null => ['customers', $customerId],
            default => null,
        };
    }

    /**
     * NF-180: the owner to lock before an operation that may grow the debt of an existing order. Read it outside the
     * transaction: a plain read inside it would fix the snapshot before the locks are held. `$switching`: the operation
     * moves the order to deferred payment.
     *
     * @return array{0: string, 1: int}|null
     */
    public function ownerOfOrder(int $orderId, bool $switching = false): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $order = DB::table('orders')->where('id', $orderId)->first(['customer_id', 'customer_company_id', 'credit_account_id']);

        if ($order === null || (! $switching && $order->credit_account_id === null)) {
            return null;
        }

        return self::owner(
            $order->customer_company_id === null ? null : (int) $order->customer_company_id,
            $order->customer_id === null ? null : (int) $order->customer_id,
        );
    }

    /**
     * NF-180: one order of locks for deferred payment, `owner → order → … → credit account`. A new order (checkout,
     * manual order) holds the owner exclusively, a change of an existing order shares it, so the two never run over the
     * same account at once: one would hold its order and want the account, the other the account and want that order.
     * The first lock of the transaction, after the cart.
     *
     * @param  array{0: string, 1: int}|null  $owner
     */
    public function lockOwner(?array $owner, bool $newOrder = false): void
    {
        if ($owner === null) {
            return;
        }

        $query = DB::table($owner[0])->where('id', $owner[1]);
        ($newOrder ? $query->lockForUpdate() : $query->sharedLock())->first(['id']);
    }

    /**
     * The active terms the customer buys with now: the company's while buying for one (CR-02), else the own.
     */
    public function accountFor(Customer $customer): ?CreditAccount
    {
        $companyId = $this->actingCompanyId($customer);

        if ($this->remembered === null) {
            return $this->ownerQuery($customer, $companyId)->where('is_active', true)->first();
        }

        $key = $customer->id.':'.$companyId;

        if (! array_key_exists($key, $this->remembered)) {
            $this->remembered[$key] = $this->ownerQuery($customer, $companyId)->where('is_active', true)->first();
        }

        return $this->remembered[$key];
    }

    /**
     * CR-07: the terms the cabinet shows: also switched off ones while something is still owed on them. Never used by
     * the checkout.
     */
    public function accountForCabinet(Customer $customer): ?CreditAccount
    {
        $account = $this->ownerQuery($customer, $this->actingCompanyId($customer))->first();

        return $account !== null && ($account->is_active || $this->figures($account)->debt > 0) ? $account : null;
    }

    /**
     * The terms of the buyer of an order: an order of a company only counts against the company, and only while
     * companies are on.
     */
    public function accountForOrder(Order $order): ?CreditAccount
    {
        return $this->accountForBuyer($order->customer_company_id, $order->customer_id);
    }

    /** The active terms a request of this company, or else of this customer, counts against. */
    public function accountForBuyer(?int $companyId, ?int $customerId): ?CreditAccount
    {
        if ($companyId !== null) {
            if (! app(CompanyAccess::class)->enabled()) {
                return null;
            }

            return CreditAccount::query()->where('customer_company_id', $companyId)->where('is_active', true)->first();
        }

        return $customerId === null ? null : $this->personalAccount($customerId);
    }

    /** The active own terms of a customer. */
    public function personalAccount(int $customerId): ?CreditAccount
    {
        return CreditAccount::query()->where('customer_id', $customerId)->where('is_active', true)->first();
    }

    public function figures(CreditAccount $account): CreditFigures
    {
        return $this->debt->figures($account->id);
    }

    public static function methodName(int $termDays): string
    {
        return trans_choice('b2b.credit.method', $termDays, ['days' => $termDays]);
    }

    public static function option(CreditAccount $account): PaymentOption
    {
        return new PaymentOption(self::KEY, self::methodName($account->term_days), __('b2b.credit.method_hint'));
    }

    /**
     * CR-04: what the payment step shows. `$due` is what would be owed: the total less the certificate, in kopecks.
     */
    public function offer(Customer $customer, int $due): CreditOffer
    {
        if ($due <= 0 || ! $this->enabled()) {
            return new CreditOffer;
        }

        try {
            $account = $this->accountFor($customer);

            if ($account === null) {
                return new CreditOffer;
            }

            $figures = $this->figures($account);

            if (app(B2bSettings::class)->credit_block_overdue && $figures->overdue > 0) {
                return new CreditOffer(reason: __('b2b.credit.reasons.overdue'));
            }

            $available = $figures->available(Money::fromRubles($account->credit_limit));

            return $due > $available
                ? new CreditOffer(reason: __('b2b.credit.reasons.available', ['amount' => Money::format($available)]))
                : new CreditOffer(self::option($account));
        } catch (Throwable $e) {
            report($e);

            return new CreditOffer;
        }
    }

    /**
     * CR-04: the check of the order just written by the checkout, after the certificate and the points; the account row
     * is the last lock. Call inside the checkout transaction.
     *
     * @throws SalesException
     */
    public function applyAtCheckout(Order $order, Customer $customer): void
    {
        $account = $this->enabled() ? $this->accountFor($customer) : null;
        $account = $account === null ? null : $this->lock($account->id);

        if ($account === null || ! $account->is_active) {
            throw new SalesException(__('sales.errors.payment_invalid'));
        }

        $due = PaymentSummary::of($order)->remaining();

        // Paid in full by the certificate or the points: nothing to compare, but the order is still attached to the
        // account, so a later edit that grows it is checked.
        if ($due > 0) {
            $figures = $this->debt->figures($account->id, $order->id, locking: true);

            if (app(B2bSettings::class)->credit_block_overdue && $figures->overdue > 0) {
                throw new SalesException(__('b2b.credit.reasons.overdue'));
            }

            $limit = Money::fromRubles($account->credit_limit);

            if ($figures->debt + $due > $limit) {
                throw new SalesException(__('b2b.credit.reasons.available', ['amount' => Money::format($figures->available($limit))]));
            }
        }

        $this->attach($order, $account);
        $order->save();
    }

    /**
     * CR-08: an order switched to the method, or a manual order with it. A sum above the limit (and, while the block is
     * on, an overdue debt) needs `credit.override` and a reason. Call inside the transaction that holds the order.
     *
     * @throws SalesException
     */
    public function switchOn(Order $order, User $actor, ?string $reason): void
    {
        $found = $this->enabled() ? $this->accountForOrder($order) : null;
        $account = $found === null ? null : $this->lock($found->id);

        if ($account === null || ! $account->is_active) {
            throw new SalesException(__('b2b.credit.errors.no_account'));
        }

        $due = PaymentSummary::of($order)->remaining();
        $figures = $this->debt->figures($account->id, $order->id, locking: true);
        $over = $figures->debt + $due > Money::fromRubles($account->credit_limit);
        $overdue = app(B2bSettings::class)->credit_block_overdue && $figures->overdue > 0;

        if ($due > 0 && ($over || $overdue)) {
            $this->override($order, $account, $actor, $reason, $figures->debt + $due);
        }

        $this->attach($order, $account);
        $order->save();
    }

    /** Takes the order out of the debt: another method was chosen. */
    public function switchOff(Order $order): void
    {
        $order->forceFill([
            'credit_account_id' => null,
            'credit_term_days' => null,
            'payment_due_at' => null,
            'credit_reminded_at' => null,
            'credit_overdue_notified_at' => null,
        ])->save();
    }

    /**
     * CR-08: an edit that grows the debt of an order of the method above the limit needs the right and a reason.
     * `$dueBefore` is «к оплате» before the edit.
     *
     * @throws SalesException
     */
    public function assertMayGrow(Order $order, int $dueBefore, User $actor, ?string $reason): void
    {
        // A cancelled order is no debt.
        if (! $this->enabled() || $order->credit_account_id === null || $order->status === OrderStatus::Cancelled) {
            return;
        }

        $due = PaymentSummary::of($order)->remaining();

        if ($due <= $dueBefore) {
            return;
        }

        $account = $this->lock($order->credit_account_id);

        if ($account === null) {
            return;
        }

        $figures = $this->debt->figures($account->id, $order->id, locking: true);
        if ($figures->debt + $due > $this->usableLimit($account)) {
            $this->override($order, $account, $actor, $reason, $figures->debt + $due);
        }
    }

    /**
     * What a save would exceed, for the preview of the editor and of a manual order; null when nothing.
     */
    public function exceeds(CreditAccount $account, ?int $orderId, int $due): ?string
    {
        $figures = $this->debt->figures($account->id, $orderId);
        $limit = $this->usableLimit($account);

        if ($figures->debt + $due <= $limit) {
            return null;
        }

        return __('b2b.credit.editor_over', ['amount' => Money::format($figures->debt + $due - $limit)]);
    }

    /**
     * CR-05: the due date of an order that was just completed; nothing for other orders.
     */
    public static function onCompleted(Order $order): void
    {
        if ($order->credit_account_id !== null && $order->credit_term_days !== null && $order->payment_due_at === null) {
            $order->payment_due_at = CarbonImmutable::now()->startOfDay()->addDays($order->credit_term_days);
        }
    }

    /**
     * CR-05: a staff member moves the due date of one order, with a reason. The reminders start over.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function moveDueDate(int $orderId, CarbonInterface $date, string $reason, User $actor): void
    {
        if (! $this->enabled() || ! app(PermissionService::class)->allows($actor, 'credit.manage')) {
            throw new AuthorizationException;
        }

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new SalesException(__('b2b.credit.errors.reason'));
        }

        DB::transaction(function () use ($orderId, $date, $reason, $actor): void {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || $order->credit_account_id === null || $order->status === OrderStatus::Cancelled) {
                throw new SalesException(__('b2b.credit.errors.not_credit'));
            }

            $old = $order->payment_due_at?->toDateString();
            $order->forceFill([
                'payment_due_at' => $date->toDateString(),
                'credit_reminded_at' => null,
                'credit_overdue_notified_at' => null,
            ])->save();

            app(AuditLogger::class)->record(AuditAction::CreditDueMoved, $actor, $order, [
                'number' => $order->number, 'changes' => ['payment_due_at' => [$old, $date->toDateString()]], 'reason' => $reason,
            ]);
        });
    }

    /**
     * «К оплате» an order would have after an edit planned with this total.
     */
    public static function dueAfter(Order $order, int $newTotal): int
    {
        $summary = PaymentSummary::of($order);

        return max(0, $newTotal - $summary->returned - $summary->certificate - $summary->paid);
    }

    public static function isCreditType(Order $order): bool
    {
        return $order->type === OrderType::Order;
    }

    private function actingCompanyId(Customer $customer): ?int
    {
        return $customer->in_companies ? app(CompanyAccess::class)->acting($customer)?->companyId : null;
    }

    /**
     * @return Builder<CreditAccount>
     */
    private function ownerQuery(Customer $customer, ?int $companyId): Builder
    {
        return CreditAccount::query()
            ->when($companyId !== null, fn ($q) => $q->where('customer_company_id', $companyId), fn ($q) => $q->where('customer_id', $customer->id));
    }

    /** The limit an existing order may grow into: zero for switched off terms and for a company while companies are off. */
    private function usableLimit(CreditAccount $account): int
    {
        $works = $account->is_active && ($account->customer_company_id === null || app(CompanyAccess::class)->enabled());

        return $works ? Money::fromRubles($account->credit_limit) : 0;
    }

    private function lock(int $accountId): ?CreditAccount
    {
        return CreditAccount::query()->whereKey($accountId)->lockForUpdate()->first();
    }

    /**
     * The snapshot of the term and of the method on the order (CR-02, CR-05).
     */
    private function attach(Order $order, CreditAccount $account): void
    {
        $due = app(B2bSettings::class)->credit_due_from === CreditDueFrom::Created
            ? CarbonImmutable::parse($order->created_at ?? now())->startOfDay()->addDays($account->term_days)
            : null;

        if ($due === null && $order->status === OrderStatus::Completed) {
            $due = CarbonImmutable::parse($order->completed_at ?? now())->startOfDay()->addDays($account->term_days);
        }

        $order->forceFill([
            'credit_account_id' => $account->id,
            'credit_term_days' => $account->term_days,
            'payment_due_at' => $due?->toDateString(),
            'credit_reminded_at' => null,
            'credit_overdue_notified_at' => null,
        ]);

        // The name is written from the locked row, with the same days as `credit_term_days`. GC-13: under a certificate
        // the chosen method is kept aside and shown together with it.
        if ($order->certificate_payment_method !== null) {
            $order->forceFill(['certificate_payment_method' => self::methodName($account->term_days)]);
            app(CertificatePayments::class)->syncMethod($order);
        } else {
            $order->forceFill(['payment_method' => self::methodName($account->term_days)]);
        }
    }

    private function override(Order $order, CreditAccount $account, User $actor, ?string $reason, int $debtAfter): void
    {
        $reason = trim((string) $reason);

        if (! app(PermissionService::class)->allows($actor, 'credit.override')) {
            throw new SalesException(__('b2b.credit.errors.over_forbidden'));
        }

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new SalesException(__('b2b.credit.errors.over_reason'));
        }

        app(AuditLogger::class)->record(AuditAction::CreditLimitOverridden, $actor, $account, [
            'order_id' => $order->id, 'number' => $order->number, 'limit' => $account->credit_limit,
            'debt_after' => Money::toRubles($debtAfter), 'reason' => $reason,
        ]);
    }
}
