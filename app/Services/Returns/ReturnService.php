<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\AuditAction;
use App\Enums\OrderChangeKind;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Enums\ReturnState;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Events\OrderChangedForReports;
use App\Exceptions\CertificateException;
use App\Exceptions\ReturnException;
use App\Exceptions\StaleDocumentException;
use App\Exceptions\StockOperationException;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Bundles\BundleAllocator;
use App\Services\Certificates\CertificatePayments;
use App\Services\Certificates\CertificateSplit;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Loyalty\ReferralRewards;
use App\Services\Orders\PaymentLedger;
use App\Services\Orders\PaymentNotifier;
use App\Services\Orders\PaymentSummary;
use App\Services\Promo\PromoRedemptionService;
use App\Services\Reports\ReportDirtyDays;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockQuantity;
use App\Services\Stock\StockService;
use App\Services\Telegram\Staff\StaffMessageSync;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\DocumentNumberGenerator;
use App\Settings\LoyaltySettings;
use App\Settings\WarehouseSettings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Throwable;

/**
 * Returns of completed orders and picked up reservations (RT-01…RT-13). A draft changes nothing. Posting and cancelling
 * are one transaction each, in the lock order of NF-110: the order, the return, the products, the variants, the promo
 * code. The status of the order, `completed_at` and the status history are never touched (D-280).
 *
 * MySQL reads a transaction from the snapshot of its first plain read, so every write transaction starts with a locking
 * read of the order; the id of the order of a return is looked up before the transaction.
 *
 * @phpstan-type LineInput array{order_item_id?: mixed, order_item_component_id?: mixed, qty?: mixed, disposition?: mixed, amount?: mixed}
 */
final class ReturnService
{
    /** Lines of one return: the printed statement stays within the memory of the hosting. */
    public const MAX_LINES = 500;

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly ReturnAmounts $amounts,
        private readonly StockService $stock,
        private readonly DocumentNumberGenerator $numbers,
        private readonly PaymentLedger $payments,
        private readonly PromoRedemptionService $promos,
        private readonly ReportDirtyDays $reportDays,
        private readonly ReturnNotifier $notifier,
        private readonly WarehouseSettings $settings,
        private readonly AuditLogger $audit,
        private readonly BundleAllocator $allocator,
        private readonly CertificatePayments $certificates,
        private readonly LoyaltyPayments $loyalty,
    ) {}

    /**
     * RT-02: why no return can be made for this order now, or null. The switch is checked by the caller.
     */
    public function blockReason(Order $order): ?string
    {
        if (! $this->isReturnable($order)) {
            return __('returns.blocked.status');
        }

        foreach ($order->items as $item) {
            if ($item->qty > $item->returned_qty) {
                return null;
            }
        }

        return __('returns.blocked.nothing_left');
    }

    /** RT-02: a completed order or a picked up reservation that is not deleted. */
    public function isReturnable(Order $order): bool
    {
        return ! $order->trashed()
            && in_array($order->type, [OrderType::Order, OrderType::Reservation], true)
            && $order->status === OrderStatus::Completed;
    }

    /** RT-02: days since completion beyond the limit of the settings, or null (a warning, never a ban). */
    public function lateDays(Order $order): ?int
    {
        $limit = $this->settings->returns_warn_days;

        if ($limit <= 0 || $order->completed_at === null) {
            return null;
        }

        $days = (int) $order->completed_at->copy()->startOfDay()->diffInDays(now()->startOfDay());

        return $days > $limit ? $days : null;
    }

    /**
     * RT-05: every position of the order with what is left of it, in the order of the order; a bundle line by its
     * components (BN-42). `$excluded` is a posted return left out of the figures.
     *
     * @return array<int|string, ReturnLineState> by {@see ReturnLineState::keyOf()}
     */
    public function lineStates(Order $order, ?int $excluded = null): array
    {
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $posted = $this->postedSums($order->id, $excluded);
        $nets = $this->amounts->nets($order, $items);
        $components = $this->componentsOf($items);
        $gone = $this->gone($items);
        $goneParts = $this->gone($components);
        $states = [];

        foreach ($items as $item) {
            if ($item->is_bundle && $item->components->isNotEmpty()) {
                // BN-43: the net amount of the line, split between its components in proportion to their shares.
                $shares = $this->allocator->allocate($nets[$item->id], array_values($item->components->map(
                    fn (OrderItemComponent $part): array => ['base' => Money::fromRubles($part->amount), 'units' => $part->qty],
                )->all()));

                foreach ($item->components->values() as $position => $part) {
                    $key = ReturnLineState::keyOf($item->id, $part->id);
                    $states[$key] = new ReturnLineState(
                        $item,
                        $posted[$key]['qty'] ?? 0,
                        $shares[$position],
                        $posted[$key]['calculated'] ?? 0,
                        $goneParts[$part->id],
                        $part,
                    );
                }

                continue;
            }

            $states[$item->id] = new ReturnLineState(
                $item,
                $posted[$item->id]['qty'] ?? 0,
                $nets[$item->id],
                $posted[$item->id]['calculated'] ?? 0,
                $gone[$item->id],
            );
        }

        return $states;
    }

    /** RT-04: what a line of this reason does with the goods by default. */
    public function defaultDisposition(ReturnReason $reason): ReturnDisposition
    {
        return ReturnDisposition::tryFrom((string) ($this->settings->returns_dispositions[$reason->value] ?? '')) ?? ReturnDisposition::Restock;
    }

    /** RT-11: the delivery price that is not yet returned by other posted returns, kopecks. */
    public function deliveryLeft(Order $order, ?int $excluded = null): int
    {
        $query = OrderReturn::query()->where('order_id', $order->id)->where('status', StockDocumentStatus::Posted->value);

        if ($excluded !== null) {
            $query->whereKeyNot($excluded);
        }

        $returned = 0;

        foreach ($query->pluck('delivery_refund') as $value) {
            $returned += Money::fromRubles((string) $value);
        }

        return max(0, Money::fromRubles($order->delivery_price) - $returned);
    }

    /**
     * @param  array{reason?: mixed, reason_comment?: mixed, delivery_refund?: mixed, lines?: list<LineInput>}  $data
     */
    public function create(int $orderId, array $data, User $user): OrderReturn
    {
        $this->authorize($user, 'create', OrderReturn::class);

        return DB::transaction(function () use ($orderId, $data, $user): OrderReturn {
            $order = $this->lockOrder($orderId);
            $this->authorize($user, 'create', OrderReturn::class);
            $this->assertReturnable($order);

            $return = new OrderReturn(['order_id' => $order->id]);
            $return->number = $this->numbers->next(StockDocumentType::CustomerReturn);
            $return->created_by_user_id = $user->id;

            $this->write($return, $order, $data, $user);

            return $return;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array{reason?: mixed, reason_comment?: mixed, delivery_refund?: mixed, lines?: list<LineInput>}  $data
     */
    public function update(int $returnId, array $data, int $version, User $user): OrderReturn
    {
        $orderId = $this->orderIdOf($returnId);

        return DB::transaction(function () use ($orderId, $returnId, $data, $version, $user): OrderReturn {
            $order = $this->lockOrder($orderId);
            $return = $this->lockReturn($returnId);
            $this->authorize($user, 'update', $return);
            $this->assertDraft($return, $version);
            $this->assertReturnable($order);
            $return->version++;
            $this->write($return, $order, $data, $user);

            return $return;
        }, self::ATTEMPTS);
    }

    public function delete(int $returnId, int $version, User $user): void
    {
        $orderId = $this->orderIdOf($returnId);

        DB::transaction(function () use ($orderId, $returnId, $version, $user): void {
            $order = $this->lockOrder($orderId);
            $return = $this->lockReturn($returnId);
            $this->authorize($user, 'delete', $return);
            $this->assertDraft($return, $version);
            $data = $this->auditData($return, $order);
            $return->delete();
            $this->audit->record(AuditAction::OrderReturnDeleted, $user, data: $data);
        }, self::ATTEMPTS);
    }

    /**
     * The drafts of a request that is being deleted go with it (RT-21). A posted return refuses the deletion. The caller
     * holds the lock of the order.
     *
     * @throws ReturnException
     */
    public function removeForDeletedOrder(Order $order, ?User $user): void
    {
        $returns = OrderReturn::query()->where('order_id', $order->id)->lockForUpdate()->get();

        if ($returns->contains(fn (OrderReturn $return): bool => $return->status === StockDocumentStatus::Posted)) {
            throw ReturnException::make('order_has_posted');
        }

        foreach ($returns->where('status', StockDocumentStatus::Draft) as $return) {
            $data = $this->auditData($return, $order);
            $return->delete();
            $this->audit->record(AuditAction::OrderReturnDeleted, $user, data: $data);
        }
    }

    /**
     * RT-06: what posting would do; nothing is written.
     *
     * @return array{lines: list<array{title: string, qty: int, disposition: ReturnDisposition, amount: int, calculated: int, stock: int|null, after: int|null, warnings: list<string>}>, goods: int, delivery: int, refund: int, applied: list<string>, certificate: array{part: int, min: int, max: int}|null, points: array{restore: int, revoke: int, kept: bool}|null}
     */
    public function preview(OrderReturn $return): array
    {
        $order = $return->order;
        $states = $this->lineStates($order);
        $lines = [];
        $goods = 0;
        $units = $this->units($return->items()->get());
        $calculatedLines = collect();

        foreach ($return->items()->get() as $line) {
            $key = ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id);
            $state = $states[$key] ?? null;

            if ($state === null) {
                continue;
            }

            $calculated = $this->amounts->calculate($state->net, $state->sold(), $state->returned, $line->qty, $state->calculated);
            // A line whose amount was not reduced follows the calculation of this moment.
            $amount = $line->amount === $line->calc_amount ? $calculated : Money::fromRubles($line->amount);
            $unit = $units[$key] ?? null;
            $stock = $unit?->stock_qty;
            $warnings = [];

            if ($line->qty > $state->available()) {
                $warnings[] = __('returns.warnings.over', ['available' => $state->available()]);
            }

            // The refusal of the posting, shown before it.
            if ($amount > $calculated) {
                $warnings[] = __('returns.errors.amount_over', ['name' => $state->name(), 'amount' => Money::format($calculated)]);
            }

            if ($line->disposition === ReturnDisposition::Restock) {
                if ($state->gone) {
                    $warnings[] = __('returns.warnings.gone');
                } elseif ($stock === null) {
                    $warnings[] = __('returns.warnings.untracked');
                }
            }

            $calculatedLines->push($line->forceFill(['calc_amount' => Money::toRubles($calculated)]));
            $lines[] = [
                'title' => $state->sku().' — '.$state->name(),
                'qty' => $line->qty,
                'disposition' => $line->disposition,
                'amount' => $amount,
                'calculated' => $calculated,
                'stock' => $stock,
                'after' => $line->disposition === ReturnDisposition::Restock && $stock !== null && ! $state->gone ? $stock + $line->qty : $stock,
                'warnings' => $warnings,
            ];
            $goods += $amount;
        }

        $delivery = Money::fromRubles($return->delivery_refund);
        // RT-18: the rules and the promo code of the order, a reminder that the return does not change them.
        $applied = $order->discounts()->where('amount', '>', 0)->pluck('name')->map(fn (mixed $name): string => (string) $name)->all();

        if (filled($order->promo_code)) {
            $applied[] = __('returns.preview.promo', ['code' => $order->promo_code]);
        }

        return ['lines' => $lines, 'goods' => $goods, 'delivery' => $delivery, 'refund' => $goods + $delivery, 'applied' => array_values($applied), 'certificate' => $this->certificateSplit($order, $return, $goods + $delivery),
            'points' => $this->pointsPreview($order, $calculatedLines, $states)];
    }

    /**
     * LP-21, LP-22: what posting would do with points; `kept` when the setting leaves the spent ones with the shop.
     *
     * @param  Collection<int, OrderReturnItem>  $lines  with the calculated amounts of this moment
     * @param  array<int|string, ReturnLineState>  $states
     * @return array{restore: int, revoke: int, kept: bool}|null null for an order without points
     */
    private function pointsPreview(Order $order, Collection $lines, array $states): ?array
    {
        if ($order->points_held <= 0 && $order->points_accrued <= 0) {
            return null;
        }

        $plan = $this->loyalty->planReturn($order, $lines, $states, $this->returnsAll($states, $this->quantities($lines)));

        return $plan === null ? null : ['restore' => $plan->restore, 'revoke' => $plan->revoke, 'kept' => $order->points_held > 0 && ! app(LoyaltySettings::class)->points_restore_on_return];
    }

    /**
     * @param  Collection<int, OrderReturnItem>  $lines
     * @return array<int|string, int> quantity by {@see ReturnLineState::keyOf()}
     */
    private function quantities(Collection $lines): array
    {
        $quantities = [];

        foreach ($lines as $line) {
            $key = ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id);
            $quantities[$key] = ($quantities[$key] ?? 0) + $line->qty;
        }

        return $quantities;
    }

    /**
     * GC-22: the part of a draft that would go to the certificate by the setting (kopecks); the stored part of a posted
     * return. 0, and no query, for an order without one.
     */
    public function certificatePart(OrderReturn $return): int
    {
        if ($return->status !== StockDocumentStatus::Draft) {
            return Money::fromRubles($return->certificate_refund ?? '0');
        }

        return $this->certificateSplit($return->order, $return, Money::fromRubles($return->refund_amount))['part'] ?? 0;
    }

    /**
     * GC-22: the calculated part and its bounds for a draft of `$refund` kopecks.
     *
     * @return array{part: int, min: int, max: int}|null null for an order not paid with a certificate
     */
    private function certificateSplit(Order $order, OrderReturn $return, int $refund): ?array
    {
        $certificate = Money::fromRubles($order->certificate_amount ?? '0');

        if ($certificate <= 0) {
            return null;
        }

        $returning = [];

        foreach ($return->items()->get() as $line) {
            $returning[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] = $line->qty;
        }

        $full = $this->returnsAll($this->lineStates($order), $returning);
        $left = max(0, Money::fromRubles((string) $order->total) - Money::fromRubles($order->returned_amount));
        [$min, $max] = CertificateSplit::bounds($refund, $certificate, $left);

        return ['part' => CertificateSplit::propose(app(LoyaltySettings::class)->certificate_refund_mode, $refund, $certificate, $left, $full), 'min' => $min, 'max' => $max];
    }

    /**
     * Whether nothing of the order is left after these quantities come back.
     *
     * @param  array<int|string, ReturnLineState>  $states
     * @param  array<int|string, int>  $returning  quantity by {@see ReturnLineState::keyOf()}
     */
    private function returnsAll(array $states, array $returning): bool
    {
        foreach ($states as $key => $state) {
            if (($returning[$key] ?? 0) < $state->available()) {
                return false;
            }
        }

        return true;
    }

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

            $states = $this->lineStates($order);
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

            if ($delivery > $this->deliveryLeft($order)) {
                throw ReturnException::make('delivery', ['amount' => Money::format($this->deliveryLeft($order))]);
            }

            $total = $goods + $delivery;

            if (Money::fromRubles($order->returned_amount) + $total > Money::fromRubles((string) $order->total)) {
                throw ReturnException::make('over_total');
            }

            $this->restock($return, $order, $lines, $states, $user);

            foreach ($lines as $line) {
                $line->save();
            }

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

                $part = $certificatePart ?? CertificateSplit::propose(app(LoyaltySettings::class)->certificate_refund_mode, $total, $certificateAmount, $left, $this->returnsAll($states, $returning));

                if ($part < $min || $part > $max) {
                    throw ReturnException::make('certificate_part', ['min' => Money::format($min), 'max' => Money::format($max)]);
                }

                $return->forceFill(['certificate_refund' => Money::toRubles($part)]);
            }

            // LP-21, LP-22: worked out before the columns of the order change; no query for an order without points.
            $points = $order->points_held > 0 || $order->points_accrued > 0 ? $this->loyalty->planReturn($order, $lines, $states, $this->returnsAll($states, $this->quantities($lines))) : null;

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
     * summaries are recalculated. A promo code released by the return is not taken back.
     *
     * @throws ReturnException|StaleDocumentException|StockOperationException|AuthorizationException
     */
    public function cancel(int $returnId, string $reason, int $version, User $user): OrderReturn
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ReturnException::make('cancel_reason');
        }

        $orderId = $this->orderIdOf($returnId);

        return DB::transaction(function () use ($orderId, $returnId, $reason, $version, $user): OrderReturn {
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

    // ------------------------------------------------------------------

    /**
     * Writes a draft from the input: header, lines, amounts. The lines are replaced as a whole.
     *
     * @param  array{reason?: mixed, reason_comment?: mixed, delivery_refund?: mixed, lines?: list<LineInput>}  $data
     */
    private function write(OrderReturn $return, Order $order, array $data, User $user): void
    {
        $reason = ReturnReason::tryFrom((string) ($data['reason'] ?? '')) ?? throw ReturnException::make('reason');
        $comment = trim((string) ($data['reason_comment'] ?? ''));

        if (mb_strlen($comment) > 500) {
            throw ReturnException::make('comment_long');
        }

        if ($reason === ReturnReason::Other && $comment === '') {
            throw ReturnException::make('comment_required');
        }

        $delivery = $this->kopecks($data['delivery_refund'] ?? null) ?? 0;
        $left = $this->deliveryLeft($order);

        if ($delivery > $left) {
            throw ReturnException::make('delivery', ['amount' => Money::format($left)]);
        }

        /** @var Collection<int|string, OrderReturnItem> $old */
        $old = $return->exists
            ? $return->items()->get()->keyBy(fn (OrderReturnItem $line): int|string => ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id))->toBase()
            : collect();
        $states = $this->lineStates($order);
        $canReduce = app(PermissionService::class)->allows($user, 'orders.edit_prices');
        $rows = [];
        $goods = 0;

        foreach ($data['lines'] ?? [] as $line) {
            $qty = $this->quantity($line['qty'] ?? null);

            if ($qty === 0) {
                continue;
            }

            $itemId = (int) ($line['order_item_id'] ?? 0);
            $componentId = (int) ($line['order_item_component_id'] ?? 0) ?: null;
            $key = ReturnLineState::keyOf($itemId, $componentId);
            // A position of another order is never taken (NF-111), nor a component of another position.
            $state = $states[$key] ?? throw ReturnException::make('unit');

            if ($state->item->id !== $itemId) {
                throw ReturnException::make('unit');
            }

            $name = $state->name();

            if (isset($rows[$key])) {
                throw ReturnException::make('duplicate', ['name' => $name]);
            }

            if ($qty > $state->available()) {
                throw ReturnException::make('over', ['name' => $name, 'available' => $state->available()]);
            }

            $disposition = ReturnDisposition::tryFrom((string) ($line['disposition'] ?? ''))
                ?? ($state->gone ? ReturnDisposition::WriteOff : $this->defaultDisposition($reason));

            if ($state->gone && $disposition === ReturnDisposition::Restock) {
                throw ReturnException::make('gone_restock', ['name' => $name]);
            }

            $calculated = $this->amounts->calculate($state->net, $state->sold(), $state->returned, $qty, $state->calculated);
            $before = $old->get($key);
            $reduced = $before !== null && $before->qty === $qty && $before->amount !== $before->calc_amount
                ? Money::fromRubles($before->amount) : null;
            $amount = $this->kopecks($line['amount'] ?? null) ?? $calculated;

            if ($amount > $calculated) {
                throw ReturnException::make('amount_over', ['name' => $name, 'amount' => Money::format($calculated)]);
            }

            // RT-10: lowering the amount needs the right to change prices; keeping what is already saved does not.
            if ($amount < $calculated && $amount !== $reduced && ! $canReduce) {
                throw new AuthorizationException(__('returns.errors.reduce_forbidden'));
            }

            $rows[$key] = [
                'state' => $state, 'qty' => $qty, 'disposition' => $disposition, 'amount' => $amount, 'calculated' => $calculated,
            ];
            $goods += $amount;
        }

        if ($rows === []) {
            throw ReturnException::make('empty');
        }

        if (count($rows) > self::MAX_LINES) {
            throw ReturnException::make('too_many', ['max' => self::MAX_LINES]);
        }

        if (Money::fromRubles($order->returned_amount) + $goods + $delivery > Money::fromRubles((string) $order->total)) {
            throw ReturnException::make('over_total');
        }

        $return->fill(['reason' => $reason, 'reason_comment' => $comment === '' ? null : $comment]);
        $return->forceFill([
            'goods_amount' => Money::toRubles($goods),
            'delivery_refund' => Money::toRubles($delivery),
            'refund_amount' => Money::toRubles($goods + $delivery),
        ])->save();

        OrderReturnItem::query()->where('return_id', $return->id)->delete();

        foreach ($rows as $row) {
            $state = $row['state'];
            $unit = $state->component ?? $state->item;
            (new OrderReturnItem([
                'return_id' => $return->id,
                'order_item_id' => $state->item->id,
                'product_id' => $unit->product_id,
                'variant_id' => $unit->variant_id,
                'qty' => $row['qty'],
                'disposition' => $row['disposition'],
            ]))->forceFill([
                'order_item_component_id' => $state->component?->id,
                'amount' => Money::toRubles($row['amount']),
                'calc_amount' => Money::toRubles($row['calculated']),
                'cost_price' => $state->costPrice(),
            ])->save();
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
        $sums = $this->postedSums($order->id);
        $items = OrderItem::query()->where('order_id', $order->id)->get(['id', 'qty', 'returned_qty', 'is_bundle']);
        $this->componentsOf($items);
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

    /**
     * @return array<int|string, array{qty: int, calculated: int}> by {@see ReturnLineState::keyOf()}, over the posted
     *                                                             returns of the order
     */
    private function postedSums(int $orderId, ?int $excluded = null): array
    {
        $query = OrderReturnItem::query()
            ->join('order_returns', 'order_returns.id', '=', 'order_return_items.return_id')
            ->where('order_returns.order_id', $orderId)
            ->where('order_returns.status', StockDocumentStatus::Posted->value);

        if ($excluded !== null) {
            $query->where('order_returns.id', '!=', $excluded);
        }

        $sums = [];

        foreach ($query->toBase()->get(['order_return_items.order_item_id as item', 'order_return_items.order_item_component_id as part', 'order_return_items.qty', 'order_return_items.calc_amount']) as $row) {
            $id = ReturnLineState::keyOf((int) $row->item, $row->part === null ? null : (int) $row->part);
            $sums[$id] ??= ['qty' => 0, 'calculated' => 0];
            $sums[$id]['qty'] += (int) $row->qty;
            $sums[$id]['calculated'] += Money::fromRubles((string) $row->calc_amount);
        }

        return $sums;
    }

    /**
     * BN-32: loads the snapshots of the bundle lines (one query, none without a bundle) and returns their rows.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, OrderItem>  $items
     * @return Collection<int, OrderItemComponent>
     */
    private function componentsOf(\Illuminate\Database\Eloquent\Collection $items): Collection
    {
        $bundles = $items->filter(fn (OrderItem $item): bool => $item->is_bundle);

        if ($bundles->isNotEmpty()) {
            $bundles->load('components');
        }

        /** @var Collection<int, OrderItemComponent> $rows */
        $rows = new Collection($bundles->flatMap(fn (OrderItem $item): array => $item->components->all())->values()->all());

        return $rows;
    }

    /**
     * RT-05: whether the unit of a position is gone from the catalogue (deleted product or variant).
     *
     * @param  Collection<int, OrderItem>|Collection<int, OrderItemComponent>|\Illuminate\Database\Eloquent\Collection<int, OrderItem>  $items  positions or components
     * @return array<int, bool> by their id
     */
    private function gone(Collection $items): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $products = Product::query()->whereIn('id', $items->pluck('product_id')->filter()->unique()->all())->pluck('id')->flip();
        $variants = ProductVariant::query()->whereIn('id', $items->pluck('variant_id')->filter()->unique()->all())->pluck('id')->flip();
        $gone = [];

        foreach ($items as $item) {
            $gone[$item->id] = $item->product_id === null || ! $products->has($item->product_id)
                || ($item->variant_id !== null ? ! $variants->has($item->variant_id) : $item->variant_label !== null);
        }

        return $gone;
    }

    /**
     * The catalogue units of the lines (with stock figures), for the preview.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, OrderReturnItem>  $lines
     * @return array<int|string, Product|ProductVariant> by {@see ReturnLineState::keyOf()}
     */
    private function units($lines): array
    {
        $products = Product::query()->whereIn('id', $lines->pluck('product_id')->filter()->unique()->all())->get(['id', 'stock_qty', 'has_variants'])->keyBy('id');
        $variants = ProductVariant::query()->whereIn('id', $lines->pluck('variant_id')->filter()->unique()->all())->get(['id', 'product_id', 'stock_qty'])->keyBy('id');
        $units = [];

        foreach ($lines as $line) {
            $unit = $line->variant_id !== null ? $variants->get($line->variant_id) : $products->get((int) $line->product_id);

            if ($unit !== null && ! ($unit instanceof Product && $unit->has_variants)) {
                $units[ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id)] = $unit;
            }
        }

        return $units;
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
     * also store switches a caller changed only in memory.
     */
    private function markReturnsUsed(): void
    {
        $repository = $this->settings->getRepository();
        $stored = $repository->getPropertyPayload(WarehouseSettings::group(), 'returns_used_at');

        if ($stored === null) {
            $stored = now()->toDateTimeString();
            $repository->updatePropertiesPayload(WarehouseSettings::group(), ['returns_used_at' => $stored]);
        }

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

    private function orderIdOf(int $returnId): int
    {
        return (int) (OrderReturn::query()->whereKey($returnId)->value('order_id') ?? throw ReturnException::make('missing'));
    }

    private function lockOrder(int $orderId): Order
    {
        return Order::query()->whereKey($orderId)->lockForUpdate()->first() ?? throw ReturnException::make('order_missing');
    }

    private function lockReturn(int $returnId): OrderReturn
    {
        return OrderReturn::query()->whereKey($returnId)->lockForUpdate()->first() ?? throw ReturnException::make('missing');
    }

    private function assertReturnable(Order $order): void
    {
        if (! $this->isReturnable($order)) {
            throw ReturnException::make('status');
        }
    }

    private function assertDraft(OrderReturn $return, int $version): void
    {
        $this->assertVersion($return, $version);

        if ($return->status !== StockDocumentStatus::Draft) {
            throw ReturnException::make('not_draft');
        }
    }

    private function assertVersion(OrderReturn $return, int $version): void
    {
        if ($return->version !== $version) {
            $name = User::query()->whereKey($return->posted_by_user_id ?? $return->created_by_user_id)->value('name');

            throw new StaleDocumentException(is_string($name) ? $name : null, $return->updated_at);
        }
    }

    private function assertOrderVersion(Order $order, int $version): void
    {
        if ((int) $order->version !== $version) {
            $name = $order->updated_by_user_id === null ? null : User::query()->whereKey($order->updated_by_user_id)->value('name');

            throw new StaleDocumentException(is_string($name) ? $name : null, $order->updated_at);
        }
    }

    private function authorize(User $user, string $ability, OrderReturn|string $subject): void
    {
        Gate::forUser($user)->authorize($ability, $subject);
    }

    /** A whole number of units; 0 or empty leaves the position out. */
    private function quantity(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (! is_numeric($value) || (int) $value != $value || (int) $value < 0) {
            throw ReturnException::make('qty');
        }

        return (int) $value;
    }

    /** Kopecks of an amount typed by a person; null for an empty field. */
    private function kopecks(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_scalar($value)) {
            throw ReturnException::make('amount');
        }

        $text = is_string($value) ? trim($value) : (string) $value;

        // A third decimal place is refused, not rounded.
        if (preg_match('/[.,]\d{3}/', (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $text)) === 1) {
            throw ReturnException::make('amount');
        }

        try {
            $kopecks = Money::fromRubles($text);
        } catch (InvalidArgumentException) {
            throw ReturnException::make('amount');
        }

        if ($kopecks < 0 || $kopecks > 999_999_999_999) {
            throw ReturnException::make('amount');
        }

        return $kopecks;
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

    /**
     * RT-25: numbers, amounts, units and source only.
     *
     * @param  Collection<int, OrderReturnItem>|\Illuminate\Database\Eloquent\Collection<int, OrderReturnItem>|null  $lines
     * @return array<string, mixed>
     */
    private function auditData(OrderReturn $return, Order $order, ?Collection $lines = null): array
    {
        $lines ??= $return->items()->get();

        return [
            'number' => $order->number,
            'return' => $return->number,
            'amount' => $return->refund_amount,
            'restocked' => (int) $lines->where('disposition', ReturnDisposition::Restock)->sum('qty'),
            'written_off' => (int) $lines->where('disposition', ReturnDisposition::WriteOff)->sum('qty'),
        ];
    }
}
