<?php

declare(strict_types=1);

namespace App\Services\Returns;

use App\Enums\AuditAction;
use App\Enums\ReturnDisposition;
use App\Enums\ReturnReason;
use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Exceptions\ReturnException;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Warehouse\DocumentNumberGenerator;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The drafts of returns (RT-01…RT-05): a draft changes nothing outside its own rows. Every write is one transaction in
 * the lock order of NF-110 and starts with a locking read of the order.
 *
 * @phpstan-import-type LineInput from ReturnService
 */
final class ReturnDrafts
{
    use ReturnGuards;

    private const ATTEMPTS = 3;

    private const INSERT_CHUNK = 200;

    public function __construct(
        private readonly ReturnLines $lines,
        private readonly ReturnAmounts $amounts,
        private readonly DocumentNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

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
        $left = $this->lines->deliveryLeft($order);

        if ($delivery > $left) {
            throw ReturnException::make('delivery', ['amount' => Money::format($left)]);
        }

        /** @var Collection<int|string, OrderReturnItem> $old */
        $old = $return->exists
            ? $return->items()->get()->keyBy(fn (OrderReturnItem $line): int|string => ReturnLineState::keyOf($line->order_item_id, $line->order_item_component_id))->toBase()
            : collect();
        $states = $this->lines->lineStates($order);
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
                ?? ($state->gone ? ReturnDisposition::WriteOff : $this->lines->defaultDisposition($reason));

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

        if (count($rows) > ReturnService::MAX_LINES) {
            throw ReturnException::make('too_many', ['max' => ReturnService::MAX_LINES]);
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
        $insert = [];

        foreach ($rows as $row) {
            $state = $row['state'];
            $unit = $state->component ?? $state->item;
            $insert[] = (new OrderReturnItem([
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
            ])->getAttributes();
        }

        // Multi-row inserts: a draft of 500 lines costs a few queries, not 500.
        foreach (array_chunk($insert, self::INSERT_CHUNK) as $chunk) {
            OrderReturnItem::query()->insert($chunk);
        }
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
}
