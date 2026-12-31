<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\AuditAction;
use App\Enums\OrderChangeKind;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnState;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Events\OrderChangedForReports;
use App\Exceptions\CertificateException;
use App\Exceptions\ReturnException;
use App\Exceptions\SalesException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateSplit;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Loyalty\ReferralRewards;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use App\Services\Orders\PaymentSummary;
use App\Services\Promo\PromoRedemptionService;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Reports\ReturnsUsedMark;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use App\Services\Telegram\Staff\StaffMessageSync;
use App\Services\Users\AuditLogger;
use App\Settings\LoyaltySettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Throwable;

/**
 * Posting and cancelling a return and marking its refund (RT-06…RT-13): one transaction each, in the lock order of
 * NF-110: the order, the return, the products, the variants, the promo code. The status of the order, `completed_at` and
 * the status history are never touched (D-280).
 *
 * Cancelling a return can grow the debt of a deferred order, so it takes the owner of the credit account before the
 * order and the account last (NF-180).
 *
 * MySQL reads a transaction from the snapshot of its first plain read, so every write transaction starts with a locking
 * read of the order; the id of the order of a return is looked up before the transaction.
 */
final class ReturnPosting
{
    use ReturnGuards;

    private const ATTEMPTS = 3;

    private const WRITE_CHUNK = 200;

    public function __construct(
        private readonly ReturnLines $lines,
        private readonly ReturnAmounts $amounts,
        private readonly StockService $stock,
        private readonly PaymentLedger $payments,
        private readonly PromoRedemptionService $promos,
        private readonly ReportDirtyDays $reportDays,
        private readonly ReturnNotifier $notifier,
        private readonly WarehouseSettings $settings,
        private readonly AuditLogger $audit,
        private readonly CertificatePayments $certificates,
        private readonly LoyaltyPayments $loyalty,
    ) {}

    /**
     * RT-06: posts the draft. `$orderVersion` and `$version` are what the person saw. `$markUsed` false is for the demo
     * data only: it leaves `returns_used_at` (RT-16) as it is, so a shop that never used returns sees none in reports.
     * `$certificatePart` is the part the staff member chose to put back on the certificate (GC-22, kopecks); null takes
     * the calculated one.
     *
     * @throws ReturnException|StaleDocumentException|AuthorizationException
     */
    public function post(int $returnId, int $orderVersion, int $version, User $user, ?RefundMark $refund = null, bool $notify = false, bool $markUsed = true, ?int $certificatePart = null): OrderReturn
    {
        $orderId = $this->orderIdOf($returnId);

        return DB::transaction(function () use ($orderId, $returnId, $orderVersion, $version, $user, $refund, $notify, $markUsed, $certificatePart): OrderReturn {
            $order = $this->lockOrder($orderId);
            $return = $this->lockReturn($returnId);
            $this->authorize($user, 'post', $return);
            $this->assertDraft($return, $version);
            $this->assertOrderVersion($order, $orderVersion);
            $this->assertReturnable($order);

            $lines = $return->items()->get();

            if ($lines->isEmpty()) {
                throw ReturnException::make('empty');
            }

            $states = $this->lines->lineStates($order);
            $goods = 0;

            foreach ($lines as $line) {
                $state = $states[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] ?? throw ReturnException::make('unit');

                if ($line->qty > $state->available()) {
                    throw ReturnException::make('over', ['name' => $state->name(), 'available' => $state->available()]);
                }

                if ($state->gone && $line->disposition === ReturnDisposition::Restock) {
                    throw ReturnException::make('gone_restock', ['name' => $state->name()]);
                }

                $calculated = $this->amounts->calculate($state->net, $state->sold(), $state->returned, $line->qty, $state->calculated);
                $amount = $line->amount === $line->calc_amount ? $calculated : Money::fromRubles($line->amount);

                if ($amount > $calculated) {
                    throw ReturnException::make('amount_over', ['name' => $state->name(), 'amount' => Money::format($calculated)]);
                }

                $line->forceFill(['amount' => Money::toRubles($amount), 'calc_amount' => Money::toRubles($calculated), 'cost_price' => $state->costPrice()]);
                $goods += $amount;
            }

            $delivery = Money::fromRubles($return->delivery_refund);

            if ($delivery > $this->lines->deliveryLeft($order)) {
                throw ReturnException::make('delivery', ['amount' => Money::format($this->lines->deliveryLeft($order))]);
            }

            $total = $goods + $delivery;

            if (Money::fromRubles($order->returned_amount) + $total > Money::fromRubles((string) $order->total)) {
                throw ReturnException::make('over_total');
            }

            $this->restock($return, $order, $lines, $states, $user);

            $this->writeLines($lines);

            // GC-22: the part that goes back to the certificate, stored with the posting itself (NF-151); no query.
            $certificateAmount = Money::fromRubles($order->certificate_amount ?? '0');
            $part = 0;

            if ($certificateAmount > 0) {
                $left = max(0, Money::fromRubles((string) $order->total) - Money::fromRubles($order->returned_amount));
                [$min, $max] = CertificateSplit::bounds($total, $certificateAmount, $left);
                $returning = [];

                foreach ($lines as $line) {
                    $returning[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] = $line->qty;
                }

                $part = $certificatePart ?? CertificateSplit::propose(app(LoyaltySettings::class)->certificate_refund_mode, $total, $certificateAmount, $left, $this->lines->returnsAll($states, $returning));

                if ($part < $min || $part > $max) {
                    throw ReturnException::make('certificate_part', ['min' => Money::format($min), 'max' => Money::format($max)]);
                }

                $return->forceFill(['certificate_refund' => Money::toRubles($part)]);
            }

            // LP-21, LP-22: worked out before the columns of the order change; no query for an order without points.
            $points = $order->points_held > 0 || $order->points_accrued > 0 ? $this->loyalty->planReturn($order, $lines, $states, $this->lines->returnsAll($states, $this->lines->quantities($lines))) : null;

            if ($points !== null) {
                $return->forceFill(['points_restored' => $points->restore, 'points_revoked' => $points->revoke]);
            }

            $return->forceFill([
                'goods_amount' => Money::toRubles($goods),
                'refund_amount' => Money::toRubles($total),
                'status' => StockDocumentStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => $user->id,
                'version' => $return->version + 1,
            ])->save();

            // RT-16: from now on the reports read returns.
            if ($markUsed) {
                $this->markReturnsUsed();
            }

            $previous = $order->returned_amount;
            $this->summarise($order);

            // Before the payment figures are recalculated.
            if ($part > 0) {
                $order->forceFill(['certificate_amount' => Money::toRubles($certificateAmount - $part)]);
            }

            if ($points !== null) {
                $order->forceFill(['points_held' => $order->points_held - $points->restore, 'points_accrued' => $order->points_accrued - $points->revoke]);
            }

            $payment = null;

            // All of it went to the certificate: there is no money to mark.
            if ($refund !== null && ($part === 0 || PaymentLedger::moneyPart($return) > 0)) {
                $payment = $this->payments->refundForReturn($order, $return, $refund, $user, StatusChangeSource::Admin);
                $return->forceFill(['refund_payment_id' => $payment->id])->save();
            }

            $this->saveOrder($order, $user, $part > 0 ? true : null);
            $this->log($order, $user, [
                ['return_posted', null, $return->number, null],
                ...$lines->map(fn (OrderReturnItem $line): array => [
                    'return_line', null, $line->qty.' × '.$line->amount,
                    mb_substr($states[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)]->name(), 0, 255),
                ])->all(),
                ['returned_amount', $previous, $order->returned_amount, null],
            ]);

            if ($order->return_state === ReturnState::Full && $this->settings->returns_release_promo) {
                $this->promos->releaseForReturn($order);
            }

            // GC-23: the certificate is locked last (D-345).
            if ($part > 0) {
                $this->certificates->refund($order, $return, $part, $user->id);
            }

            // LP-42: the accounts of an invitation are locked in order before either is touched.
            $referrals = app(ReferralRewards::class);
            $referral = $referrals->lockForReturn($order);

            if ($points !== null) {
                $this->loyalty->postReturn($order, $return, $points, $user->id);
            }

            if ($referral !== null) {
                $referrals->returnPosted($referral, $order, $return->id, $user->id);
            }

            $this->audit->record(AuditAction::OrderReturnPosted, $user, $return, $this->auditData($return, $order, $lines));

            DB::afterCommit(function () use ($order, $return, $notify): void {
                $this->afterChange($order);

                try {
                    if ($notify && $this->settings->returns_notify_customer) {
                        $this->notifier->announce($return);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $return;
        }, self::ATTEMPTS);
    }

    /**
     * RT-09: undoes a posted return made by mistake: the goods put back to stock are taken again (all or nothing), the
     * summaries are recalculated. A promo code released by the return is not taken back. CR-08: a deferred debt that
     * grows above the limit needs `credit.override`; the reason of the cancellation is the reason of the override.
     *
     * @throws ReturnException|StaleDocumentException|StockOperationException|SalesException|AuthorizationException
     */
    public function cancel(int $returnId, string $reason, int $version, User $user): OrderReturn
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ReturnException::make('cancel_reason');
        }

        $orderId = $this->orderIdOf($returnId);
        $credit = app(CreditService::class);
        $owner = $credit->ownerOfOrder($orderId);

        return DB::transaction(function () use ($orderId, $returnId, $reason, $version, $user, $credit, $owner): OrderReturn {
            $credit->lockOwner($owner);
            $order = $this->lockOrder($orderId);
            $return = $this->lockReturn($returnId);
            $this->authorize($user, 'post', $return);

            if ($return->status !== StockDocumentStatus::Posted) {
                throw ReturnException::make('not_posted');
            }

            $this->assertVersion($return, $version);

            if ($return->refundPayment !== null && $return->refundPayment->voided_at === null) {
                throw ReturnException::make('refund_active');
            }

            $lines = $return->items()->get();
            $restocked = $lines->filter(fn (OrderReturnItem $line): bool => $line->restocked_qty > 0 && $line->product_id !== null);

            if ($restocked->isNotEmpty()) {
                $skus = $this->bundleSkus($restocked);
                $this->stock->withdraw(
                    $restocked->map(fn (OrderReturnItem $line): StockQuantity => new StockQuantity((int) $line->product_id, $line->variant_id, $line->restocked_qty, $skus[$line->order_item_id] ?? null))->values()->all(),
                    $this->context($return, $restocked, $user)->withReason(StockMovementReason::ReturnCancelled),
                );
            }

            $return->forceFill([
                'status' => StockDocumentStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $user->id,
                'cancel_reason' => $reason,
                'version' => $return->version + 1,
            ])->save();

            $dueBefore = PaymentSummary::of($order)->remaining();
            $previous = $order->returned_amount;
            $this->summarise($order);

            // GC-23: what this return put on the certificate is taken back, or nothing is cancelled.
            if (($part = Money::fromRubles($return->certificate_refund ?? '0')) > 0) {
                try {
                    $this->certificates->takeBack($order, $return, $part, $user->id);
                } catch (CertificateException $e) {
                    throw new ReturnException($e->getMessage());
                }
            }

            // LP-42: the accounts of an invitation are locked in order before either is touched.
            $referrals = app(ReferralRewards::class);
            $referral = $referrals->lockForReturnCancel($order);

            // LP-24: the points after the certificate (D-345).
            $this->loyalty->cancelReturn($order, $return, $user->id);

            if ($referral !== null) {
                $referrals->returnCancelled($referral, $order, $return->id, $user);
            }

            $this->saveOrder($order, $user);
            $this->log($order, $user, [
                ['return_cancelled', null, $return->number, null],
                ['return_cancel_reason', null, $reason, null],
                ['returned_amount', $previous, $order->returned_amount, null],
            ]);
            $this->audit->record(AuditAction::OrderReturnCancelled, $user, $return, $this->auditData($return, $order, $lines));

            // CR-08, NF-180: the credit account is the last lock; a refusal rolls the whole cancellation back.
            $credit->assertMayGrow($order, $dueBefore, $user, $reason);

            DB::afterCommit(function () use ($order, $return): void {
                $this->afterChange($order);

                // The return is no longer posted, so the mark of the order does not reach its day.
                try {
                    if ($this->reportDays->enabled() && $return->posted_at !== null) {
                        $this->reportDays->mark($return->posted_at->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d'));
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $return;
        }, self::ATTEMPTS);
    }

    /**
     * RT-13: «Отметить возврат денег» on a posted return that has no active refund yet.
     *
     * @throws ReturnException|StaleDocumentException|AuthorizationException
     */
    public function markRefunded(int $returnId, int $version, RefundMark $mark, User $user, bool $notify = false): OrderReturn
    {
        $orderId = $this->orderIdOf($returnId);

        return DB::transaction(function () use ($orderId, $returnId, $version, $mark, $user, $notify): OrderReturn {
            $order = $this->lockOrder($orderId);
            $return = $this->lockReturn($returnId);

            // The payment right is checked by the journal; here the return itself must be open to the person.
            $this->authorize($user, 'view', $return);

            if ($return->status !== StockDocumentStatus::Posted) {
                throw ReturnException::make('not_posted');
            }

            $this->assertVersion($return, $version);

            if ($return->refundPayment !== null && $return->refundPayment->voided_at === null) {
                throw ReturnException::make('already_refunded');
            }

            $payment = $this->payments->refundForReturn($order, $return, $mark, $user, StatusChangeSource::Admin);
            $return->forceFill(['refund_payment_id' => $payment->id, 'version' => $return->version + 1])->save();
            $this->saveOrder($order, $user);

            $amount = Money::fromRubles($payment->amount);
            $summary = PaymentSummary::of($order);
            DB::afterCommit(function () use ($order, $payment, $notify, $amount, $summary): void {
                $this->afterChange($order);

                try {
                    if ($notify) {
                        app(PaymentNotifier::class)->announce($order, $payment->id, PaymentLedger::EVENT_REFUND, $amount, $summary);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $return;
        }, self::ATTEMPTS);
    }

    /**
     * The figures of posting written back in multi-row statements (an upsert by id: the lines exist and are under the
     * lock of the return).
     *
     * @param  Collection<int, OrderReturnItem>  $lines
     */
    private function writeLines(Collection $lines): void
    {
        foreach ($lines->chunk(self::WRITE_CHUNK) as $chunk) {
            OrderReturnItem::query()->upsert(
                $chunk->map(fn (OrderReturnItem $line): array => $line->getAttributes())->values()->all(),
                ['id'],
                ['amount', 'calc_amount', 'cost_price', 'restocked_qty'],
            );
        }
    }

    /**
     * RT-08: the «на склад» lines go back through the stock service; a unit without tracking and a unit that is gone
     * get nothing (`restocked_qty` 0). `order_items.stock_applied_qty` describes the sale and stays.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, OrderReturnItem>  $lines
     * @param  array<int|string, ReturnLineState>  $states
     */
    private function restock(OrderReturn $return, Order $order, $lines, array $states, User $user): void
    {
        $wanted = $lines->filter(fn (OrderReturnItem $line): bool => $line->disposition === ReturnDisposition::Restock
            && $line->product_id !== null && ! $states[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)]->gone)->values();
        $applied = [];

        if ($wanted->isNotEmpty()) {
            $skus = $this->bundleSkus($wanted);
            $results = $this->stock->receive(
                $wanted->map(fn (OrderReturnItem $line): StockQuantity => new StockQuantity((int) $line->product_id, $line->variant_id, $line->qty, $skus[$line->order_item_id] ?? null))->values()->all(),
                $this->context($return, $wanted, $user)->withReason(StockMovementReason::CustomerReturn),
            );

            foreach ($results as $index => $result) {
                $applied[$wanted[$index]->id] = $result->applied;
            }
        }

        foreach ($lines as $line) {
            $line->restocked_qty = $applied[$line->id] ?? 0;
        }
    }

    /**
     * BN-44: the article of the bundle of every component line, for the journal; no query without one.
     *
     * @param  Collection<int, OrderReturnItem>  $lines
     * @return array<int, string> by order item id
     */
    private function bundleSkus(Collection $lines): array
    {
        $ids = $lines->filter(fn (OrderReturnItem $line): bool => $line->order_item_component_id !== null)->pluck('order_item_id')->unique()->values()->all();

        return $ids === [] ? [] : OrderItem::query()->whereKey($ids)->pluck('sku', 'id')->map(fn (mixed $sku): string => (string) $sku)->all();
    }

    /**
     * @param  Collection<int, OrderReturnItem>  $lines
     */
    private function context(OrderReturn $return, Collection $lines, User $user): StockContext
    {
        $labels = OrderItem::query()->whereKey($lines->pluck('order_item_id')->all())
            ->whereNotNull('variant_id')->whereNotNull('variant_label')->pluck('variant_label', 'variant_id');
        $componentIds = $lines->pluck('order_item_component_id')->filter()->values()->all();

        if ($componentIds !== []) {
            $labels = $labels->union(OrderItemComponent::query()->whereKey($componentIds)
                ->whereNotNull('variant_id')->whereNotNull('variant_label')->pluck('variant_label', 'variant_id'));
        }

        return StockContext::by($user)
            ->withDocument(StockDocumentType::CustomerReturn, $return->id, $return->number)
            ->withVariantLabels($labels->all());
    }

    /**
     * RT-07: `returned_qty`, `returned_amount` and `return_state` from the posted returns; the payment status follows
     * the amount still due (RT-12). The order is saved by {@see saveOrder()}.
     */
    private function summarise(Order $order): void
    {
        $sums = $this->lines->postedSums($order->id);
        $items = OrderItem::query()->where('order_id', $order->id)->get(['id', 'qty', 'returned_qty', 'is_bundle']);
        $this->lines->componentsOf($items);
        $changes = [];
        $partChanges = [];
        $full = true;
        $any = false;

        foreach ($items as $item) {
            if ($item->is_bundle && $item->components->isNotEmpty()) {
                $complete = [];

                foreach ($item->components as $part) {
                    $returned = $sums[ReturnLineState::keyOf($item->id, $part->id)]['qty'] ?? 0;
                    $any = $any || $returned > 0;
                    $full = $full && $returned >= $part->qty;
                    $complete[] = intdiv($returned, max($part->unit_qty, 1));

                    if ($returned !== $part->returned_qty) {
                        $partChanges[$returned][] = $part->id;
                    }
                }

                // BN-44: the line counts the complete bundles that came back.
                $returned = min($complete);
            } else {
                $returned = $sums[$item->id]['qty'] ?? 0;
                $any = $any || $returned > 0;
                $full = $full && $returned >= $item->qty;
            }

            if ($returned !== $item->returned_qty) {
                $changes[$returned][] = $item->id;
            }
        }

        foreach ($changes as $qty => $ids) {
            OrderItem::query()->whereKey($ids)->toBase()->update(['returned_qty' => $qty]);
        }

        foreach ($partChanges as $qty => $ids) {
            OrderItemComponent::query()->whereKey($ids)->toBase()->update(['returned_qty' => $qty]);
        }

        $amount = 0;

        foreach (OrderReturn::query()->where('order_id', $order->id)->where('status', StockDocumentStatus::Posted->value)->pluck('refund_amount') as $value) {
            $amount += Money::fromRubles((string) $value);
        }

        $order->forceFill([
            'returned_amount' => Money::toRubles($amount),
            'return_state' => ! $any ? ReturnState::None : ($full ? ReturnState::Full : ReturnState::Partial),
        ]);
    }

    /** RT-06: the version moves, the payment summary is recalculated in the same transaction (RT-12). */
    private function saveOrder(Order $order, User $user, ?bool $returnedToCertificate = null): void
    {
        $order->version = (int) $order->version + 1;
        $order->updated_by_user_id = $user->id;
        $this->payments->sync($order, $returnedToCertificate);
    }

    private function afterChange(Order $order): void
    {
        try {
            OrderChangedForReports::dispatch($order);
            app(StaffMessageSync::class)->redrawCopies($order);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * RT-16: sets `returns_used_at` once, inside the transaction of the posting. It is decided by the stored row, never
     * by the settings object or its cache: a posting that was rolled back (refused, or a deadlock retry) leaves no trace
     * in either, because both are touched after commit only. The one row is written past `Settings::save()`, which would
     * also store switches a caller changed only in memory. The property is locked, so no `save()` ever writes it back
     * (a stale settings object cannot clear the mark); the repository write below ignores the lock.
     */
    private function markReturnsUsed(): void
    {
        $repository = $this->settings->getRepository();
        $stored = $repository->getPropertyPayload(WarehouseSettings::group(), 'returns_used_at');

        if ($stored === null) {
            $stored = now()->toDateTimeString();
            $repository->updatePropertiesPayload(WarehouseSettings::group(), ['returns_used_at' => $stored]);
        }

        // Registered first: whatever read the mark in this request reads it again.
        DB::afterCommit(fn () => app(ReturnsUsedMark::class)->forget());

        if ($this->settings->returns_used_at === $stored) {
            return;
        }

        // Registered before the callback that marks the report days, so that one reads the new value.
        DB::afterCommit(function () use ($stored): void {
            $this->settings->returns_used_at = (string) $stored;
            // There is no per-class forget: the other groups are reloaded too (as the IndexNow sender does).
            app(SettingsCacheFactory::class)->build(WarehouseSettings::repository())->clear();
        });
    }

    private function assertOrderVersion(Order $order, int $version): void
    {
        if ((int) $order->version !== $version) {
            $name = $order->updated_by_user_id === null ? null : User::query()->whereKey($order->updated_by_user_id)->value('name');

            throw new StaleDocumentException(is_string($name) ? $name : null, $order->updated_at);
        }
    }

    /**
     * @param  list<array{0: string, 1: string|null, 2: string|null, 3: string|null}>  $rows
     */
    private function log(Order $order, User $user, array $rows): void
    {
        $batch = (string) Str::uuid();
        $now = now();
        $insert = [];

        foreach ($rows as [$field, $old, $new, $label]) {
            $insert[] = [
                'order_id' => $order->id, 'batch_uuid' => $batch, 'kind' => OrderChangeKind::Return->value, 'field' => $field,
                'order_item_id' => null, 'item_label' => $label, 'old_value' => $old, 'new_value' => $new,
                'user_id' => $user->id, 'created_at' => $now,
            ];
        }

        foreach (array_chunk($insert, 200) as $chunk) {
            OrderChange::query()->insert($chunk);
        }
    }
}
