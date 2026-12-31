<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\DiscountRuleType;
use App\Enums\OrderChangeKind;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PriceSource;
use App\Enums\PromoFailure;
use App\Enums\SalesMode;
use App\Enums\StatusChangeSource;
use App\Enums\StockMovementReason;
use App\Events\OrderChangedForReports;
use App\Events\OrderItemsChanged;
use App\Exceptions\CertificateException;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\SalesException;
use App\Jobs\SendCompanyOrderNotices;
use App\Jobs\SendMailNotification;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\User;
use App\Services\Access\CatalogAccess;
use App\Services\Age\AgeGate;
use App\Services\Analytics\TrafficSource;
use App\Services\Automation\AutomationDispatcher;
use App\Services\B2b\Credit\CreditService;
use App\Services\Bundles\BundleChoice;
use App\Services\Certificates\CertificatePayments;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\Membership;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\EmailNormalizer;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Discounts\DiscountEngine;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountRuleRepository;
use App\Services\Discounts\PromoCombiner;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\ResolvedPrice;
use App\Services\Promo\PromoLine;
use App\Services\Promo\PromoRedemptionService;
use App\Services\Promo\PromoResult;
use App\Services\Promo\PromoService;
use App\Services\Promo\PromoViewer;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\SalesModeResolver;
use App\Services\Stock\StockChange;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockEffect;
use App\Services\Stock\StockService;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Variants\OrderItemSnapshot;
use App\Settings\B2bSettings;
use App\Settings\NotificationSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use App\Support\DiscountMath;
use App\Support\Money;
use App\Support\PhoneNormalizer;
use App\Support\QtyLimit;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * Editing the contents of an order before it is handed over (section 24, OE-01…OE-15). One save is one transaction:
 * lock the order, check the version (OE-08), the status (OE-01) and the permissions (OE-11), diff the form against the
 * stored order, move the stock through {@see StockService::applyItemChanges()} (OE-04, OE-05), write items, fields and
 * totals (kopecks, OE-06), write the change log with one batch id (OE-07) and move the version with a conditional UPDATE.
 * Everything the form says is re-checked here; nothing is trusted from the client. The customer is told after commit.
 *
 * {@see preview()} builds the same plan without writing anything (OE-10); {@see createFromInquiry()} turns an inquiry
 * into an order through the same pipeline (OE-12), {@see createManual()} enters an order by hand (DO-09) with it.
 */
final class OrderEditor
{
    /** Attempts of the transaction when the database reports a deadlock. */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly StockService $stock,
        private readonly PriceResolver $resolver,
        private readonly PromoService $promos,
        private readonly AutoDiscounts $autoDiscounts,
        private readonly DiscountEngine $engine,
        private readonly DiscountRuleRepository $discountRules,
        private readonly PromoCombiner $combiner,
        private readonly OrderItemSnapshot $snapshots,
        private readonly PermissionService $permissions,
        private readonly OrderNumberGenerator $numbers,
        private readonly NotificationSettings $notifications,
        private readonly ManualOrderResolver $manual,
        private readonly PromoRedemptionService $redemptions,
        private readonly AgeGate $age,
        private readonly OrderDeskSettings $desk,
        private readonly OrderDeliveryEditor $deliveryEditor,
        private readonly EditorBundles $bundles,
    ) {}

    /**
     * OE-01: order `new` / `confirmed` / `ready`, reservation `new` / `reserved`. Inquiries, shipped, completed,
     * cancelled and expired requests are not editable.
     */
    public static function isEditable(Order $order): bool
    {
        return match ($order->type) {
            OrderType::Order => in_array($order->status, [OrderStatus::New, OrderStatus::Confirmed, OrderStatus::Ready], true),
            OrderType::Reservation => in_array($order->status, [OrderStatus::New, OrderStatus::Reserved], true),
            OrderType::Inquiry => false,
        };
    }

    /**
     * Why the order cannot be edited (the hint of the disabled button), null when it can.
     */
    public static function blockReason(Order $order): ?string
    {
        if (self::isEditable($order)) {
            return null;
        }

        return $order->type === OrderType::Inquiry
            ? __('order_edit.errors.not_editable_inquiry')
            : __('order_edit.errors.not_editable_status', ['status' => $order->status->label($order->type)]);
    }

    /**
     * The staff member may open the editor: `orders.update` and `orders.edit_items` (OE-11).
     */
    public function mayEdit(User $user): bool
    {
        return $this->permissions->allowsAll($user, ['orders.update', 'orders.edit_items']);
    }

    public function mayEditPrices(User $user): bool
    {
        return $this->permissions->allows($user, 'orders.edit_prices');
    }

    /**
     * The plan of a save without writing anything (OE-10): diff, totals, stock effect per line, warnings. Checks the
     * same rules as {@see apply()}, except the version.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function preview(int $orderId, EditData $data, User $actor): EditPlan
    {
        $order = Order::query()->whereKey($orderId)->first() ?? throw new SalesException(__('order_edit.errors.not_found'));

        $this->assertMayEdit($order, $actor);

        $plan = $this->build($order, $data, $actor, false);
        $plan->effects = $this->stock->previewItemChanges($order, $plan->stockChanges);
        $this->finish($order, $plan);
        $this->planCertificate($order, $data, $plan, $actor, warn: true);
        $this->warnCredit($order, $plan);
        $this->checkGrownOrderLimit($order, $plan);

        if ($plan->points !== $plan->oldPoints) {
            $plan->warnings[] = __('loyalty.order.editor_change', ['old' => $plan->oldPoints, 'new' => $plan->points]).($plan->points < $plan->oldPoints
                ? ' '.__('loyalty.order.editor_back', ['count' => $plan->oldPoints - $plan->points]) : '');
        }

        return $plan;
    }

    /**
     * CR-08: the credit account is the last lock of the edit: switching the method and a growing debt are checked
     * against the limit in the same transaction.
     *
     * @throws SalesException
     */
    private function applyCredit(Order $order, EditPlan $plan, int $dueBefore, User $actor, ?string $reason): void
    {
        $credit = app(CreditService::class);

        match ($plan->creditSwitch) {
            true => $credit->switchOn($order, $actor, $reason),
            false => $credit->switchOff($order),
            null => $credit->assertMayGrow($order, $dueBefore, $actor, $reason),
        };
    }

    /** OE-10: the save would exceed the credit limit. */
    private function warnCredit(Order $order, EditPlan $plan): void
    {
        $credit = app(CreditService::class);

        if ($plan->creditSwitch === false || ($plan->creditSwitch === null && $order->credit_account_id === null) || ! $credit->enabled()) {
            return;
        }

        $account = $plan->creditSwitch === true ? $credit->accountForOrder($order) : $order->creditAccount;
        $due = CreditService::dueAfter($order, $plan->newTotal);

        if ($account !== null && ($plan->creditSwitch === true || $due > PaymentSummary::of($order)->remaining())
            && ($over = $credit->exceeds($account, $order->id, $due)) !== null) {
            $plan->warnings[] = $over;
        }
    }

    /**
     * CR-08: «Оплата с отсрочкой» is chosen or left in the editor; other changes of the method are not offered.
     *
     * @throws SalesException
     */
    private function planPayment(Order $order, EditData $data, EditPlan $plan, bool $creating): void
    {
        $key = $data->paymentMethod;

        if ($creating || $key === null || $key === '' || ! CreditService::isCreditType($order)
            || ($key === CreditService::KEY) === ($order->credit_account_id !== null)) {
            return;
        }

        $credit = app(CreditService::class);

        if (! $credit->enabled()) {
            throw new SalesException(__('sales.errors.payment_invalid'));
        }

        if ($key === CreditService::KEY) {
            $account = $credit->accountForOrder($order) ?? throw new SalesException(__('b2b.credit.errors.no_account'));
            $name = CreditService::methodName($account->term_days);
        } else {
            $name = null;

            foreach (app(CheckoutMethods::class)->allPayments() as $option) {
                $name = $option->key === $key ? $option->name : $name;
            }

            $name ?? throw new SalesException(__('sales.errors.payment_invalid'));
        }

        $plan->creditSwitch = $key === CreditService::KEY;
        // GC-13: under a certificate the chosen method is kept aside.
        $plan->orderFields[$order->certificate_payment_method !== null ? 'certificate_payment_method' : 'payment_method'] = $name;
        $plan->changes[] = new PlannedChange(OrderChangeKind::Field, 'payment_method', null, null, $order->payment_method, $name);
    }

    /**
     * The plan of «Создать заказ из заявки» without writing anything (OE-10, OE-12): the new order is built in memory.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function previewNewOrder(Order $inquiry, EditData $data, User $actor): EditPlan
    {
        if (! $this->permissions->allows($actor, 'orders.create_from_inquiry')) {
            throw new AuthorizationException;
        }

        $order = new Order;
        $order->type = OrderType::Order;
        $order->status = OrderStatus::New;
        $order->customer_group_id = $inquiry->customer_group_id;
        $order->stock_applied = $this->stock->trackingEnabled();

        $plan = $this->build($order, $data, $actor, true);
        $plan->effects = $this->stock->previewItemChanges($order, $plan->stockChanges);
        $this->finish($order, $plan);
        $this->checkBuyerLimit($this->buyerMembership($inquiry->customer_company_id, $inquiry->customer_id), $plan->newTotal, $plan);

        return $plan;
    }

    /**
     * The price list price (kopecks) of a product or variant for the group stored in the order and the quantity (OE-03):
     * the default of an added position and the result of «Пересчитать по прайсу». Null when the unit does not exist.
     */
    public function listPrice(Order $order, int $productId, ?int $variantId, int $qty): ?int
    {
        $product = Product::withTrashed()->find($productId);

        if ($product === null) {
            return null;
        }

        $variant = $variantId === null ? null : ProductVariant::withTrashed()->where('product_id', $productId)->find($variantId);

        if ($variantId !== null && $variant === null) {
            return null;
        }

        $variant?->setRelation('product', $product);
        $group = app(ContractPrices::class)->applyForOrder(($order->customer_group_id === null ? null : CustomerGroup::query()->find($order->customer_group_id)) ?? CustomerGroup::guest(), $order->customer_id, $order->customer_company_id);

        return $this->resolver->resolve($variant ?? $product, $group, max(1, $qty))->unitPrice;
    }

    /**
     * Name, article and unit of a product or variant for a new row of the form; `parts` is the composition of a bundle.
     *
     * @param  array<int, int>  $choice  BN-67: the chosen variants of a bundle
     * @return array{name: string, sku: string, unit: string, parts: string|null}|null
     */
    public function describeUnit(int $productId, ?int $variantId, array $choice = []): ?array
    {
        $product = Product::withTrashed()->find($productId);
        $variant = $variantId === null ? null : ProductVariant::withTrashed()->where('product_id', $productId)->find($variantId);

        if ($product === null || ($variantId !== null && $variant === null)) {
            return null;
        }

        $snapshot = $this->snapshots->for($product, $variant);

        return [
            'name' => $snapshot['variant_label'] !== null ? $snapshot['name'].' ('.$snapshot['variant_label'].')' : $snapshot['name'],
            'sku' => $snapshot['sku'],
            'unit' => $snapshot['unit'],
            'parts' => $product->isBundle() ? $this->bundles->describe($product, $choice) : null,
        ];
    }

    /**
     * GC-20: what the certificate of the order moves by this save; nothing is read for an order without one.
     */
    private function planCertificate(Order $order, EditData $data, EditPlan $plan, User $actor, bool $warn = false): void
    {
        if ($order->gift_certificate_id === null) {
            return;
        }

        $move = app(CertificatePayments::class)->editorPlan($order, $plan->newTotal, $data->redeemCertificate, $actor);
        $plan->certificateRestore = $move['restore'];
        $plan->certificateRedeem = $move['redeem'];

        if ($warn && $move['restore'] > 0) {
            $plan->warnings[] = __('certificates.order.editor_restore', ['amount' => Money::format($move['restore'])]);
        }

        if ($warn && $move['redeem'] > 0) {
            $plan->warnings[] = __('certificates.order.editor_redeem', ['amount' => Money::format($move['redeem'])]);
        }
    }

    /**
     * Saves the form (24.5).
     *
     * @throws ConcurrentEditException the order changed after the form was opened
     * @throws SalesException a rule was violated, or the stock is short (the whole save is rolled back)
     * @throws AuthorizationException
     */
    public function apply(int $orderId, int $expectedVersion, EditData $data, User $actor): EditResult
    {
        $credit = app(CreditService::class);
        $owner = $credit->ownerOfOrder($orderId, $data->paymentMethod === CreditService::KEY);

        return DB::transaction(function () use ($orderId, $expectedVersion, $data, $actor, $credit, $owner): EditResult {
            $credit->lockOwner($owner);
            /** @var Order|null $order */
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null) {
                throw new SalesException(__('order_edit.errors.not_found'));
            }

            $this->assertVersion($order, $expectedVersion);
            $this->assertMayEdit($order, $actor);
            $dueBefore = PaymentSummary::of($order)->remaining();

            $plan = $this->build($order, $data, $actor, false);
            $this->planCertificate($order, $data, $plan, $actor);

            if (! $plan->hasChanges()) {
                return new EditResult($order, false, null, $plan->oldTotal, $plan->oldTotal);
            }

            $this->checkGrownOrderLimit($order, $plan, saving: true);

            $this->bundles->lock($plan);
            $plan->effects = $this->stock->applyItemChanges($order, $plan->stockChanges, $this->stockContext($actor, $plan));
            $this->finish($order, $plan);

            // Last lock of the order, products, variants, promo code sequence (19.5, 22.6).
            if ($order->promo_code_id !== null) {
                PromoCode::query()->whereKey($order->promo_code_id)->lockForUpdate()->first();
            }

            // GC-20: the certificate after the promo code (D-345); the excess goes back by itself.
            app(CertificatePayments::class)->applyEdit($order, $plan->newTotal, $data->redeemCertificate, $actor);

            // LP-17: the points account is locked last (D-345).
            if ($plan->points > 0 || $plan->oldPoints > 0) {
                app(LoyaltyPayments::class)->applyEdit($order, $plan->points, $actor);
            }

            // RP-12: the first staff member who saves an edit becomes responsible; persist() writes the order.
            $order->manager_id ??= $actor->id;
            $this->persist($order, $plan);
            $this->applyCredit($order, $plan, $dueBefore, $actor, $data->creditReason);

            $batch = (string) Str::uuid();
            $this->writeLog($order, $plan, $batch, $actor);
            $this->bumpVersion($order, $expectedVersion, $actor);

            $oldTotal = $plan->oldTotal;
            $newTotal = $plan->newTotal;
            DB::afterCommit(function () use ($order, $oldTotal, $newTotal, $data, $batch, $actor): void {
                app(NewRequestsCounter::class)->forget();
                OrderItemsChanged::dispatch($order, $oldTotal, $newTotal, $data->notifyCustomer, $batch, $actor);
            });

            return new EditResult($order->refresh(), true, $batch, $oldTotal, $newTotal);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The «Комментарий менеджера» action of the order card (OE-07, OE-08): one transaction updates the comment, moves
     * the version and writes one `order_changes` row. An unchanged comment writes nothing.
     *
     * @throws SalesException the order is gone
     * @throws AuthorizationException the actor lacks `orders.update`
     */
    public function saveManagerComment(int $orderId, ?string $comment, User $actor): bool
    {
        if (! $this->permissions->allows($actor, 'orders.update')) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($orderId, $comment, $actor): bool {
            /** @var Order|null $order */
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null) {
                throw new SalesException(__('order_edit.errors.not_found'));
            }

            $old = $this->blankToNull($order->manager_comment);
            $new = $this->blankToNull($comment);

            if ($old === $new) {
                return false;
            }

            $order->manager_comment = $new;
            $order->saveQuietly();

            OrderChange::query()->create([
                'order_id' => $order->id,
                'batch_uuid' => (string) Str::uuid(),
                'kind' => OrderChangeKind::Field,
                'field' => 'manager_comment',
                'order_item_id' => null,
                'item_label' => null,
                'old_value' => $old,
                'new_value' => $new,
                'user_id' => $actor->id,
                'created_at' => now(),
            ]);
            $this->bumpVersion($order, (int) $order->version, $actor);

            return true;
        });
    }

    /**
     * OE-12: an inquiry becomes an order. Creates a request of the `order` type through the same pipeline as an edit
     * (stock by OE-04, prices from the price list for the group of the inquiry, source_order_id = the inquiry, a number
     * from the common counter), closes the inquiry with the comment «Создан заказ Z-…» and, per the setting, mails the
     * customer. The form of the inquiry is checked against `$expectedVersion` like any edit.
     *
     * @throws ConcurrentEditException
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function createFromInquiry(Order $inquiry, int $expectedVersion, EditData $data, User $actor): Order
    {
        return DB::transaction(function () use ($inquiry, $expectedVersion, $data, $actor): Order {
            /** @var Order|null $locked */
            $locked = Order::query()->whereKey($inquiry->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw new SalesException(__('order_edit.errors.not_found'));
            }

            if (! $this->permissions->allows($actor, 'orders.create_from_inquiry')) {
                throw new AuthorizationException;
            }

            $this->assertVersion($locked, $expectedVersion);

            if ($locked->type !== OrderType::Inquiry || ! in_array($locked->status, [OrderStatus::New, OrderStatus::InProgress], true)) {
                throw new SalesException(__('order_edit.errors.inquiry_not_open'));
            }

            if (Order::query()->where('source_order_id', $locked->id)->exists()) {
                throw new SalesException(__('order_edit.errors.inquiry_converted'));
            }

            $order = $this->draft((string) Str::uuid(), $actor);
            $order->consent_at = $locked->consent_at;
            $order->consent_ip = $locked->consent_ip;
            $order->user_agent = $locked->user_agent;
            $order->customer_id = $locked->customer_id;
            $order->customer_group_id = $locked->customer_group_id;
            $order->customer_group_name = $locked->customer_group_name;
            // CO-05: the order stays with the company of the inquiry.
            $order->customer_company_id = $locked->customer_company_id;
            // CX-10: an inquiry has no invoice; the new order takes the payer as the inquiry recorded it, or as it is now.
            $order->payer_snapshot = $locked->payer_snapshot
                ?? ($locked->customer_id === null ? null : ($locked->customer === null ? null : PayerSnapshot::for($locked->customer)));
            $order->promo_link_id = $locked->promo_link_id;
            // OE-12 / TN-01: the channel and the Telegram chat decide where status messages go and how the order is counted.
            $order->channel = $locked->channel;
            $order->telegram_account_id = $locked->telegram_account_id;
            $order->source_order_id = $locked->id;
            // AN-16: the order keeps the traffic source of the inquiry.
            $order->forceFill($locked->only(TrafficSource::COLUMNS));

            $plan = $this->storeNewOrder($order, $data, $actor, function (EditPlan $plan) use ($locked): void {
                // PV-13 (г): the confirmation of the inquiry carries over only while the form still holds the confirmed number.
                $newPhone = (string) ($plan->orderFields['customer_phone'] ?? '');
                $plan->orderFields['phone_verified'] = $locked->phone_verified
                    && $newPhone !== ''
                    && $newPhone === (PhoneNormalizer::normalize((string) $locked->customer_phone) ?? $locked->customer_phone);
            });
            $this->checkBuyerLimit($this->buyerMembership($order->customer_company_id, $order->customer_id), $plan->newTotal);

            $from = $locked->status;
            $locked->status = OrderStatus::Closed;
            $locked->version = $locked->version + 1;
            $locked->updated_by_user_id = $actor->id;
            $locked->manager_id ??= $actor->id;
            $locked->save();

            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => OrderStatus::New,
                'user_id' => $actor->id,
                'source' => StatusChangeSource::Admin,
                'comment' => __('order_edit.history.created_from_inquiry', ['number' => $locked->number]),
                'created_at' => now(),
            ]);
            OrderStatusHistory::query()->create([
                'order_id' => $locked->id,
                'from_status' => $from,
                'to_status' => OrderStatus::Closed,
                'user_id' => $actor->id,
                'source' => StatusChangeSource::Admin,
                'comment' => __('order_edit.history.inquiry_closed', ['number' => $order->number]),
                'created_at' => now(),
            ]);

            $notify = $data->notifyCustomer && $this->notifications->notify_customer_new && filled($order->customer_email);
            DB::afterCommit(function () use ($order, $notify): void {
                app(NewRequestsCounter::class)->forget();
                OrderChangedForReports::dispatch($order);
                // AR-03: «новое обращение»; `OrderCreated` is not dispatched for these (D-239).
                app(AutomationDispatcher::class)->orderCreated($order);

                if ($notify) {
                    // Only the customer is told: the shop made this order itself.
                    SendMailNotification::dispatch($order->id, SendMailNotification::CUSTOMER_PLACED);
                }
            });

            return $order->refresh()->load('items');
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The plan of «Создать заказ» (manual order) without writing anything (DO-09), with the same checks as the save.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function previewManual(ManualOrderData $data, User $actor): EditPlan
    {
        $this->assertMayCreate($actor);
        $context = $this->manual->resolve($data, $actor);
        $order = $this->manualDraft($data, $context, $actor);

        $plan = $this->build($order, $this->manualEditData($data, $context), $actor, true, $this->manualPricing($data, $context));
        $this->assertManualLines($plan, $data, $actor);
        $this->previewPoints($data, $order, $plan, $actor);
        $certificate = $this->previewCertificate($data, $order, $plan, $actor);
        $received = $this->manualPayment($data, $plan, $actor, $certificate);

        if ($context->payment?->key === CreditService::KEY && $context->customer !== null
            && ($account = app(CreditService::class)->accountForOrder($order)) !== null
            && ($over = app(CreditService::class)->exceeds($account, null, max(0, $plan->newTotal - $certificate - ($received ?? 0)))) !== null) {
            $plan->warnings[] = $over;
        }

        $plan->effects = $this->stock->previewItemChanges($order, $plan->stockChanges);
        $this->finish($order, $plan, $this->mayEditPrices($actor));
        $plan->warnings = [...$plan->warnings, ...$this->manualWarnings($plan, $context)];
        $this->checkBuyerLimit($context->company, $plan->newTotal, $plan);

        return $plan;
    }

    /**
     * DO-09, DO-10: an order entered by a staff member. One transaction: the checks, the draft, the stock under lock
     * (order, products, variants, promo code), the number, the positions with snapshots, the promo code, the history and
     * the journal. A repeated save of the same page (same UUID) returns the order that exists. The customer is told after
     * commit.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function createManual(ManualOrderData $data, User $actor): Order
    {
        $this->assertMayCreate($actor);

        if (! Str::isUuid($data->uuid)) {
            throw new SalesException(__('order_desk.manual.errors.stale_form'));
        }

        $existing = $this->existingManual($data->uuid, $actor);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(fn (): Order => $this->storeManual($data, $actor), self::DEADLOCK_ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            // A parallel save of the same page won: the whole attempt was rolled back, the stock was not taken twice.
            return $this->existingManual($data->uuid, $actor) ?? throw $e;
        }
    }

    private function existingManual(string $uuid, User $actor): ?Order
    {
        $order = Order::withTrashed()->where('uuid', $uuid)->first();

        if ($order === null) {
            return null;
        }

        if ($order->channel !== OrderChannel::Manual || $order->created_by_user_id !== $actor->id) {
            throw new SalesException(__('order_desk.manual.errors.stale_form'));
        }

        return $order->load('items');
    }

    private function storeManual(ManualOrderData $data, User $actor): Order
    {
        // NF-180: the first lock of a deferred order, before anything is read in this transaction.
        if ($data->paymentMethod === CreditService::KEY) {
            app(CreditService::class)->lockOwner(CreditService::owner($data->companyId, $data->customerId), newOrder: true);
        }

        $context = $this->manual->resolve($data, $actor);
        $order = $this->manualDraft($data, $context, $actor);
        $viewer = $context->promoViewer();
        $code = trim((string) $data->promoCode);
        $pricing = $this->manualPricing($data, $context);
        $applied = null;

        // PM-11: the code is locked and counted last, after the products and variants. A code that lost to the
        // automatic discounts is not counted (DS-12).
        $claim = function (EditPlan $plan) use (&$applied, $code, $viewer, $pricing, $context, $order): void {
            if ($code === '' || $plan->promoLost) {
                return;
            }

            $applied = $this->redemptions->claim($code, $this->promoLines($plan, $context->priceGroup, withDiscounts: true), $viewer);

            if (! $applied->isApplied()) {
                throw new SalesException((string) $applied->message);
            }

            $pricing($plan, $context->priceGroup, $applied);
            $this->retotal($plan);
            $order->forceFill(['promo_code_id' => $applied->code?->id, 'promo_code' => $applied->code?->code]);
        };

        $plan = $this->storeNewOrder($order, $this->manualEditData($data, $context), $actor, function (EditPlan $plan) use ($data, $actor, $context): void {
            $level = $this->assertManualLines($plan, $data, $actor);
            $plan->orderFields['age_confirmed_level'] = $level?->value;
            $plan->orderFields['phone_verified'] = $context->phoneVerified;
        }, $pricing, $claim, $this->mayEditPrices($actor));

        if ($applied !== null) {
            $this->redemptions->record($order, $applied, $viewer);
        }

        // LP-17: points lower the total before the certificate pays it; the certificate is locked first (D-345).
        $points = null;

        if ($data->points > 0) {
            if ($data->certificateId !== null) {
                app(CertificatePayments::class)->lock($data->certificateId);
            }

            $points = app(LoyaltyPayments::class)->manual($order, $data->points, $actor);
            $plan->newTotal = Money::fromRubles((string) $order->total);
        }

        // CO-08: on the sum as created, with the membership read under lock; refused only when the shop chose so.
        $this->checkBuyerLimit($context->company, $plan->newTotal);

        // GC-18: the certificate after the promo code (D-345).
        if ($data->certificateId !== null) {
            app(CertificatePayments::class)->payManual($order, $data->certificateId, $actor);
        }

        if ($points !== null) {
            app(LoyaltyPayments::class)->complete($order, $points, $actor);
        }

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => OrderStatus::New,
            'user_id' => $actor->id,
            'source' => StatusChangeSource::Admin,
            'comment' => $context->source === null
                ? __('order_edit.history.created_manually')
                : __('order_edit.history.created_manually_from', ['source' => $context->source]),
            'created_at' => now(),
        ]);

        // RB-12: identifiers and codes only, never personal data.
        app(AuditLogger::class)->record(AuditAction::OrderCreatedManually, $actor, $order, [
            'number' => $order->number,
            'consent_source' => $context->consentSource?->value,
        ]);

        // DO-06: «Оплата получена», in the same transaction. The created order is announced once, without a payment notice.
        $received = $this->manualPayment($data, $plan, $actor, Money::fromRubles($order->certificate_amount ?? '0'));

        if ($received !== null) {
            app(PaymentLedger::class)->recordPayment($order->id, 1, new PaymentData($received, method: $order->payment_method), $actor);
        }

        // CR-08: the last lock; a sum above the limit needs the right and a reason.
        if ($context->payment?->key === CreditService::KEY) {
            app(CreditService::class)->switchOn($order->refresh(), $actor, $data->creditReason);
        }

        // DO-10: the ordinary transition of the status; one notification about the created order is enough.
        if ($this->desk->manual_order_status === OrderStatus::Confirmed) {
            app(OrderService::class)->changeStatus($order, OrderStatus::Confirmed, $actor, quiet: true);
        }

        $notify = $data->notifyCustomer;
        DB::afterCommit(function () use ($order, $notify): void {
            app(NewRequestsCounter::class)->forget();

            try {
                OrderChangedForReports::dispatch($order);
                app(AutomationDispatcher::class)->orderCreated($order);
                app(ManualOrderNotifier::class)->announce($order, $notify);
            } catch (Throwable $e) {
                report($e);
            }

            // CO-11: `OrderCreated` is not dispatched for these (D-239). The letter follows the subscription of the
            // managers of the company, not «Уведомить покупателя».
            if ($order->customer_company_id !== null) {
                try {
                    SendCompanyOrderNotices::dispatch($order->id);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        return $order->refresh()->load('items');
    }

    /**
     * A new, unsaved order of a staff member with the defaults every creation path shares.
     */
    private function draft(string $uuid, User $actor): Order
    {
        $order = new Order;
        $order->uuid = $uuid;
        // The number is allocated after products and variants are locked (checkout lock order, D-053).
        $order->number = 'tmp-'.Str::random(20);
        $order->type = OrderType::Order;
        $order->status = OrderStatus::New;
        $order->customer_name = '';
        $order->customer_phone = '';
        $order->delivery_price = '0.00';
        $order->updated_by_user_id = $actor->id;
        // RP-12: the creator of an order is responsible for it.
        $order->manager_id = $actor->id;
        // The flag of OE-04: the stock of the new order is counted when the shop counts stock at all.
        $order->stock_applied = $this->stock->trackingEnabled();

        return $order;
    }

    private function manualDraft(ManualOrderData $data, ManualOrderContext $context, User $actor): Order
    {
        $order = $this->draft($data->uuid, $actor);
        $order->channel = OrderChannel::Manual;
        $order->customer_id = $context->customer?->id;
        $order->customer_group_id = $context->snapshotGroup?->exists === true ? $context->snapshotGroup->id : null;
        $order->customer_group_name = $context->snapshotGroup?->name;
        $order->customer_company_id = $context->company?->companyId;
        $order->payer_snapshot = $context->customer === null ? null : PayerSnapshot::forBuyer($context->customer, $context->company);
        $order->payment_method = $context->payment?->name;
        $order->desired_date = $data->desiredDate?->copy()->startOfDay();
        // DO-07: the address of the staff member is not the address of the buyer (D-240).
        $order->consent_at = now();
        $order->consent_ip = CustomerAnonymizer::NO_IP;
        $order->forceFill([
            'consent_source' => $context->consentSource,
            'manual_source' => $context->source,
            'created_by_user_id' => $actor->id,
            'review_request_allowed' => $data->reviewRequest && $this->reviewRequestsOn(),
        ]);

        return $order;
    }

    /** RV-27. */
    private function reviewRequestsOn(): bool
    {
        $reviews = app(ReviewSettings::class);

        return $reviews->enabled && $reviews->requests_enabled;
    }

    private function manualEditData(ManualOrderData $data, ManualOrderContext $context): EditData
    {
        return new EditData(
            $data->items,
            $data->customerName,
            $context->phone,
            $context->email,
            $context->delivery?->name,
            $data->deliveryAddress,
            0,
            $data->manualDiscount,
            $data->customerComment,
            $data->managerComment,
            $data->notifyCustomer,
            destination: $data->destination,
            pickupPointId: $data->pickupPointId,
        );
    }

    /**
     * DS-20: the automatic discounts of a manual order (the group of the buyer, the channel «Вручную») and then the code
     * variant of DS-12, with the lines of the plan carrying both.
     */
    private function manualDiscounts(ManualOrderData $data, ManualOrderContext $context, EditPlan $plan, CustomerGroup $group, string $code, PromoViewer $viewer): ?PromoResult
    {
        $rules = $data->applyDiscounts ? $this->autoDiscounts->rules() : [];

        if ($rules === [] && $code === '') {
            return null;
        }

        $lines = $this->promoLines($plan, $group);
        $discountLines = [];

        foreach ($lines as $line) {
            $planned = $plan->lines[$line->key];
            $discountLines[] = DiscountLine::fromPromoLine($line, $this->costOf($planned), $planned->source === PriceSource::Manual);
        }

        $outcome = $this->combiner->choose($lines, $discountLines, $rules, $this->autoDiscounts->context($viewer->groupId, OrderChannel::Manual), $code, $viewer);
        $plan->discounts = $outcome->discounts;
        $plan->autoDiscount = $outcome->discounts->total();

        foreach ($plan->lines as $index => $planned) {
            $planned->autoDiscount = $outcome->discounts->lineFor($index);
        }

        return $outcome->promo;
    }

    private function costOf(PlannedLine $line): ?int
    {
        // BN-22: the purchase price of a bundle is that of its composition.
        if ($line->bundle !== null) {
            return $line->bundle->cost;
        }

        $cost = $line->variant->cost_price ?? $line->product?->cost_price;

        return $cost === null ? null : Money::fromRubles((string) $cost);
    }

    /**
     * GC-18: what the certificate of a manual order would pay, for the preview; the right and the code were checked when
     * the code was typed and are checked again at the save.
     *
     * @throws AuthorizationException|CertificateException
     */
    private function previewCertificate(ManualOrderData $data, Order $order, EditPlan $plan, User $actor): int
    {
        if ($data->certificateId === null) {
            return 0;
        }

        $payments = app(CertificatePayments::class);
        $amount = $payments->previewManual($order, $data->certificateId, $plan->newTotal, $actor);
        $plan->warnings[] = __('certificates.order.editor_redeem', ['amount' => Money::format($amount)]);

        return $amount;
    }

    /**
     * LP-17: what the points of a manual order would take off, for the preview; read only.
     */
    private function previewPoints(ManualOrderData $data, Order $order, EditPlan $plan, User $actor): void
    {
        if ($data->points <= 0) {
            return;
        }

        $rests = [];

        foreach ($plan->lines as $index => $line) {
            $rests[$index] = max(0, $line->total() - $line->autoDiscount - $line->promoDiscount);
        }

        app(LoyaltyPayments::class)->assertCompanyAllows($order);
        $plan->points = app(LoyaltyPayments::class)->quoteStaff($actor, $order->customer_id, $rests, $plan->promoDiscount, $plan->manualDiscount, $data->points);
        $plan->newTotal = max(0, $plan->newTotal - $plan->points * 100);
        $plan->warnings[] = __('loyalty.order.manual_spend', ['count' => $plan->points]);
    }

    /**
     * DO-06: the amount of «Оплата получена» (what the certificate leaves when empty), null when it is not ticked.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    private function manualPayment(ManualOrderData $data, EditPlan $plan, User $actor, int $certificate = 0): ?int
    {
        if (! $data->paymentReceived) {
            return null;
        }

        if (! app(PaymentLedger::class)->mayManage($actor)) {
            throw new AuthorizationException;
        }

        $due = max(0, $plan->newTotal - $certificate);

        if ($due === 0) {
            throw new SalesException(__('payments.errors.not_required'));
        }

        $amount = $data->paymentAmount ?? $due;

        if ($amount <= 0) {
            throw new SalesException(__('payments.errors.amount_invalid'));
        }

        if ($amount > $due) {
            throw new SalesException(__('payments.errors.over_remainder', ['remaining' => Money::format($due)]));
        }

        return $amount;
    }

    /**
     * DO-05, DO-06, DS-20: the delivery price (typed in, or by the rules of the method), the automatic discounts and the promo code of the plan. Without a
     * claimed result the code is only evaluated; a code that does not apply refuses the order.
     *
     * @return Closure(EditPlan, CustomerGroup, ?PromoResult=): void
     */
    private function manualPricing(ManualOrderData $data, ManualOrderContext $context): Closure
    {
        $viewer = $context->promoViewer();
        $code = trim((string) $data->promoCode);

        return function (EditPlan $plan, CustomerGroup $group, ?PromoResult $claimed = null) use ($data, $context, $viewer, $code): void {
            $plan->deliveryPrice = $data->deliveryPrice ?? $this->ruleDeliveryPrice($context, $data, $plan);

            // The claimed result already stands on the discounts calculated before the claim.
            $evaluated = $claimed === null ? $this->manualDiscounts($data, $context, $plan, $group, $code, $viewer) : null;
            $result = $claimed ?? $evaluated;

            if ($code === '' || $result === null) {
                return;
            }

            if ($result->failure === PromoFailure::AutoDiscountBetter) {
                $plan->promoLost = true;
                $plan->warnings[] = __('discounts.cart.code_not_better', ['code' => $result->code->code ?? $code]);

                return;
            }

            if (! $result->isApplied()) {
                throw new SalesException((string) $result->message);
            }

            $plan->promo = $result;
            $plan->promoDiscount = $result->discount;

            foreach ($plan->lines as $index => $line) {
                $line->promoDiscount = $result->discountFor($index);
            }

            // PM-02: a free delivery code wins over a typed price.
            if ($result->freeDelivery) {
                $plan->deliveryPrice = 0;
            }
        };
    }

    /**
     * The price by the rules of the method (DO-05); a method that cannot deliver the order needs a typed price.
     *
     * @throws SalesException
     */
    private function ruleDeliveryPrice(ManualOrderContext $context, ManualOrderData $data, EditPlan $plan): int
    {
        if ($context->delivery === null) {
            return 0;
        }

        $quote = $this->deliveryEditor->quote($context->delivery, $data->destination, $plan);

        if ($quote->unavailable !== null) {
            throw new SalesException($quote->unavailable->message());
        }

        return $quote->price;
    }

    /**
     * @return list<PromoLine>
     */
    private function promoLines(EditPlan $plan, CustomerGroup $group, bool $withDiscounts = false): array
    {
        $lines = [];

        foreach ($plan->lines as $index => $line) {
            if ($line->product !== null) {
                $promoLine = PromoLine::make($index, $line->product, $line->variant?->id, $line->qty, $line->price, $this->promoOldPrice($line, $group));
                $lines[] = $withDiscounts ? $promoLine->withAutoDiscount($line->autoDiscount) : $promoLine;
            }
        }

        return $lines;
    }

    private function retotal(EditPlan $plan): void
    {
        $plan->newTotal = max(0, $plan->newItemsTotal - $plan->autoDiscount - $plan->promoDiscount - $plan->manualDiscount - $plan->points * 100 + $plan->deliveryPrice);
        $plan->orderFields['delivery_price'] = Money::toRubles($plan->deliveryPrice);
        $plan->orderFields['auto_discount'] = Money::toRubles($plan->autoDiscount);
        $plan->orderFields['promo_discount'] = Money::toRubles($plan->promoDiscount);
        $plan->orderFields['total'] = Money::toRubles($plan->newTotal);
    }

    /**
     * Rules of a manual order on its positions: «Цена по запросу» needs the price right (DO-04), restricted products need
     * the age box (DO-08).
     *
     * @return AgeRestriction|null the level the staff member confirmed
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    private function assertManualLines(EditPlan $plan, ManualOrderData $data, User $actor): ?AgeRestriction
    {
        $products = [];

        foreach ($plan->lines as $line) {
            if ($line->product === null) {
                continue;
            }

            if ($line->product->price_on_request && ! $this->mayEditPrices($actor)) {
                throw new AuthorizationException(__('order_edit.errors.prices_forbidden'));
            }

            $products[] = $line->product;
        }

        $level = $this->age->requiredForProducts($products);

        if ($level !== null && ! $data->ageConfirmed) {
            throw new SalesException(__('order_desk.manual.errors.age_required', ['age' => $level->minAge()]));
        }

        return $level;
    }

    /**
     * DO-04: what the storefront would not let the buyer do; a warning, never a refusal.
     *
     * @return list<string>
     */
    private function manualWarnings(EditPlan $plan, ManualOrderContext $context): array
    {
        $warnings = [];
        $access = $context->priceGroup->exists ? app(CatalogAccess::class)->forGroupId($context->priceGroup->id) : null;
        $modes = app(SalesModeResolver::class);

        foreach ($plan->lines as $line) {
            if ($line->product === null) {
                continue;
            }

            if ($access !== null && ! $access->canSeeProduct($line->product)) {
                $warnings[] = __('order_desk.manual.warnings.hidden_for_group', ['name' => $line->label]);
            }

            $mode = $modes->resolve($line->variant?->setRelation('product', $line->product) ?? $line->product)->mode;

            if (in_array($mode, [SalesMode::Inquiry, SalesMode::Showcase], true)) {
                $warnings[] = __('order_desk.manual.warnings.sales_mode', ['name' => $line->label, 'mode' => $mode->label()]);
            }
        }

        $minimum = $access->minOrderAmount ?? app(SalesSettings::class)->min_order_amount;

        if ($minimum > 0 && $plan->newItemsTotal < $minimum) {
            $warnings[] = __('order_desk.manual.warnings.min_order', ['min' => Money::format($minimum)]);
        }

        return $warnings;
    }

    /**
     * The membership behind an order of a company; nothing is read for a personal order or with companies off.
     */
    private function buyerMembership(?int $companyId, ?int $customerId): ?Membership
    {
        $access = app(CompanyAccess::class);

        if ($companyId === null || $customerId === null || ! $access->enabled()) {
            return null;
        }

        $customer = Customer::query()->find($customerId);

        return $customer === null ? null : $access->membership($customer, $companyId);
    }

    /** CO-08 for an existing order: only a change that raises the total is concerned. */
    private function checkGrownOrderLimit(Order $order, EditPlan $plan, bool $saving = false): void
    {
        if ($plan->newTotal > $plan->oldTotal) {
            $this->checkBuyerLimit($this->buyerMembership($order->customer_company_id, $order->customer_id), $plan->newTotal, $saving ? null : $plan);
        }
    }

    /**
     * CO-08 for the orders of staff: with the setting on a sum above the limit of the buyer is refused, off it is only
     * a warning of the preview (`$plan`).
     *
     * @throws SalesException
     */
    private function checkBuyerLimit(?Membership $company, int $sum, ?EditPlan $plan = null): void
    {
        $limit = $company?->exceededLimit($sum);

        if ($limit === null) {
            return;
        }

        if (app(B2bSettings::class)->company_order_limit_manual) {
            throw new SalesException(__('b2b.companies.staff_limit.refused', ['limit' => Money::format($limit)]));
        }

        if ($plan !== null) {
            $plan->warnings[] = __('b2b.companies.staff_limit.warning', ['limit' => Money::format($limit)]);
        }
    }

    /**
     * DO-01: the switch and the permission, both through the policy.
     *
     * @throws AuthorizationException
     */
    private function assertMayCreate(User $actor): void
    {
        if (! Gate::forUser($actor)->allows('create', Order::class)) {
            throw new AuthorizationException;
        }
    }

    /**
     * The shared part of «Создать заказ из заявки» and the manual order (OE-12, DO-09): saves the draft, plans it, takes
     * the stock under lock, numbers it and writes the positions. Runs inside the caller's transaction.
     *
     * @param  Closure(EditPlan): void  $adjust  checks and fields of the plan, before the stock moves
     * @param  Closure|null  $pricing  see {@see build()}
     * @param  Closure(EditPlan): void|null  $afterStock  runs once the products and variants are locked (the promo code)
     */
    private function storeNewOrder(Order $order, EditData $data, User $actor, Closure $adjust, ?Closure $pricing = null, ?Closure $afterStock = null, bool $showCost = true): EditPlan
    {
        $order->save();

        $plan = $this->build($order, $data, $actor, true, $pricing);
        $adjust($plan);
        $this->bundles->lock($plan);
        // SJ-04: the items of a new order are a creation, not an edit. The promo code is locked and the number taken
        // after the products (19.5) and before the journal row, which carries the number.
        $plan->effects = $this->stock->applyItemChanges(
            $order,
            $plan->stockChanges,
            $this->stockContext($actor, $plan)->withReason(StockMovementReason::OrderCreated),
            function (array $effects) use ($order, $plan, $afterStock): void {
                $plan->effects = $effects;

                if ($afterStock !== null) {
                    $afterStock($plan);
                }

                $order->number = $this->numbers->next(OrderType::Order);
                $order->save();
            },
        );
        $this->finish($order, $plan, $showCost);
        $this->persist($order, $plan);
        $order->version = 1;
        $order->syncOriginalAttribute('version');

        return $plan;
    }

    /**
     * SJ-05: the staff member and, for existing positions, the stored variant labels of the journal rows.
     */
    private function stockContext(User $actor, EditPlan $plan): StockContext
    {
        $labels = [];

        foreach ($plan->lines as $line) {
            if ($line->variant !== null && $line->variantLabel !== null) {
                $labels[$line->variant->id] = $line->variantLabel;
            }
        }

        foreach ([...array_map(fn (PlannedLine $line): ?OrderItem => $line->item, $plan->lines), ...$plan->removed] as $item) {
            if ($item !== null && $item->variant_id !== null && $item->variant_label !== null) {
                $labels[(int) $item->variant_id] = $item->variant_label;
            }
        }

        return StockContext::by($actor, StatusChangeSource::Admin)->withVariantLabels($labels);
    }

    /**
     * @throws ConcurrentEditException
     */
    private function assertVersion(Order $order, int $expectedVersion): void
    {
        if ((int) $order->version !== $expectedVersion) {
            $name = $order->updated_by_user_id === null ? null : User::query()->whereKey($order->updated_by_user_id)->value('name');

            throw new ConcurrentEditException($name, $order->updated_at);
        }
    }

    /**
     * @throws SalesException
     * @throws AuthorizationException
     */
    private function assertMayEdit(Order $order, User $actor): void
    {
        if (! $this->mayEdit($actor)) {
            throw new AuthorizationException;
        }

        if (! self::isEditable($order)) {
            throw new SalesException((string) self::blockReason($order));
        }
    }

    /**
     * Compares the form with the stored order and computes everything a save would write, except the stock effect.
     * `$creating` builds a new, still empty order (OE-12): no stored positions and no field diff to log. `$pricing` sets
     * the delivery price and the promo code of a manual order once the positions are priced.
     */
    private function build(Order $order, EditData $data, User $actor, bool $creating, ?Closure $pricing = null): EditPlan
    {
        $canPrices = $this->mayEditPrices($actor);
        $plan = new EditPlan;
        /** @var Collection<int, OrderItem> $stored */
        $stored = $creating ? new Collection : $order->items()->get()->keyBy('id');

        $requests = $this->merge($data, $stored);

        if ($requests === []) {
            throw new SalesException(__('order_edit.errors.empty'));
        }

        $products = Product::withTrashed()->whereIn('id', array_values(array_filter(array_unique(array_map(fn (array $r): ?int => $r['productId'], $requests)))))->get()->keyBy('id');
        $variantIds = array_values(array_filter(array_unique(array_map(fn (array $r): ?int => $r['variantId'], $requests))));
        $variants = $variantIds === [] ? new Collection : ProductVariant::withTrashed()->whereIn('id', $variantIds)->get()->keyBy('id');

        foreach ($variants as $variant) {
            $card = $products->get($variant->product_id);

            if ($card !== null) {
                $variant->setRelation('product', $card);
            }
        }

        // CP-05: the order's buyer is priced with their price list.
        $group = app(ContractPrices::class)->applyForOrder(($order->customer_group_id === null ? null : CustomerGroup::query()->find($order->customer_group_id)) ?? CustomerGroup::guest(), $order->customer_id, $order->customer_company_id);
        $units = [];

        foreach ($requests as $key => $request) {
            $units[$key] = $this->unit($request, $products, $variants);
        }

        // BN-40: an added bundle is checked on the live composition before it is priced.
        $quotes = [];

        foreach ($requests as $key => $request) {
            $product = $products->get($request['productId'] ?? 0);

            if ($request['item'] === null && $product?->isBundle()) {
                $quotes[$key] = $this->bundles->quoteNew($product, $request['choice']);
            }
        }

        $snapshots = $this->storedBundles($stored, $group);
        $priceables = array_values(array_filter($units));
        $book = $priceables === [] ? null : $this->resolver->preload($priceables, $group);

        foreach ($requests as $key => $request) {
            $product = $products->get($request['productId'] ?? 0);
            // A line with a choice has its own card, with the figures of the chosen variants.
            $unit = $units[$key];

            if (isset($quotes[$key]) && $request['choice'] !== []) {
                $product = $unit = $quotes[$key]->bundle;
            }

            $line = $this->line($request, $unit, $product, $group, $book, $canPrices);

            if (isset($quotes[$key])) {
                $line->bundle = $this->bundles->fromQuote($quotes[$key], $group, BundleChoice::canonical($request['choice']));
            } elseif ($line->item?->is_bundle) {
                $line->bundle = $snapshots[$line->item->id] ?? null;
                $this->keepWeight($product, $line->item);

                if ($line->bundle !== null && $line->qty > $line->oldQty) {
                    $this->bundles->assertMayGrow($line->bundle, $line->label);
                }
            } elseif ($product?->isBundle() && $line->qty > $line->oldQty) {
                // A bundle never sells as an ordinary product: a row without a snapshot cannot grow.
                throw new SalesException(__('bundles.errors.editor_unavailable', ['name' => $product->name]));
            }

            $plan->lines[] = $line;
        }

        $keptIds = array_filter(array_map(fn (PlannedLine $line): ?int => $line->item?->id, $plan->lines));
        $plan->removed = array_values($stored->filter(fn (OrderItem $item): bool => ! in_array($item->id, $keptIds, true))->all());

        foreach ($plan->removed as $item) {
            if (isset($snapshots[$item->id])) {
                $plan->removedBundles[$item->id] = $snapshots[$item->id];
            }
        }

        $this->planStock($plan);
        $this->planTotals($order, $data, $plan, $group, $canPrices, $actor, $pricing);
        $this->planFields($order, $data, $plan, $canPrices, $creating);
        $this->planPayment($order, $data, $plan, $creating);
        $this->deliveryEditor->plan($order, $data, $plan, $creating);

        if (! $creating) {
            $this->planItemChanges($plan);
        }

        return $plan;
    }

    /**
     * BN-38: the parcel of an edited order weighs a stored bundle as the order recorded it (a bundle card without its
     * own weight has none). In memory only: the editor never saves a product.
     */
    private function keepWeight(?Product $product, OrderItem $item): void
    {
        if ($product !== null && $product->weight_g === null && $item->weight_g !== null) {
            $product->setRawAttributes(array_merge($product->getAttributes(), ['weight_g' => $item->weight_g]), true);
        }
    }

    /**
     * The compositions of the stored bundle lines (BN-32); no query for an order without one.
     *
     * @param  Collection<int, OrderItem>  $stored
     * @return array<int, PlannedBundle>
     */
    private function storedBundles(Collection $stored, CustomerGroup $group): array
    {
        $items = $stored->filter(fn (OrderItem $item): bool => $item->is_bundle);

        if ($items->isEmpty()) {
            return [];
        }

        EloquentCollection::make($items->values()->all())->load('components');

        return $this->bundles->fromSnapshots(array_values($items->all()), $group);
    }

    /**
     * The positions of the form merged by product and variant and attached to the stored rows (OE-13).
     *
     * @param  Collection<int, OrderItem>  $stored
     * @return array<string, array{item: OrderItem|null, productId: int|null, variantId: int|null, qty: int, price: int|null, recalculate: bool, choice: array<int, int>}>
     */
    private function merge(EditData $data, Collection $stored): array
    {
        $byKey = [];

        foreach ($stored as $item) {
            $byKey[$this->key($item->product_id, $item->variant_id, $item->id, $item->bundle_choice)] ??= $item;
        }

        $requests = [];

        foreach ($data->items as $edit) {
            $choice = '';

            if ($edit->itemId !== null) {
                $item = $stored->get($edit->itemId) ?? throw new SalesException(__('order_edit.errors.item_missing'));
                $productId = $item->product_id;
                $variantId = $item->variant_id;
            } else {
                $productId = $edit->productId ?? throw new SalesException(__('order_edit.errors.product_missing'));
                $variantId = $edit->variantId;
                $choice = BundleChoice::canonical($edit->choice);
                // BN-67: a repeated addition joins a stored line only with the same choice.
                $item = $byKey[$this->key($productId, $variantId, 0, $choice)] ?? null;
            }

            $key = $this->key($productId, $variantId, $item->id ?? 0, $item === null ? $choice : $item->bundle_choice);

            if (isset($requests[$key])) {
                $requests[$key]['qty'] += $edit->qty;
                $requests[$key]['price'] ??= $edit->price;
                $requests[$key]['recalculate'] = $requests[$key]['recalculate'] || $edit->recalculate;
                $requests[$key]['item'] ??= $item;

                continue;
            }

            $requests[$key] = [
                'item' => $item,
                'productId' => $productId,
                'variantId' => $variantId,
                'qty' => $edit->qty,
                'price' => $edit->price,
                'recalculate' => $edit->recalculate,
                'choice' => $edit->itemId === null ? $edit->choice : [],
            ];
        }

        return $requests;
    }

    /** BN-67: bundle lines that chose differently are different positions and never merge. */
    private function key(?int $productId, ?int $variantId, int $itemId, ?string $choice = null): string
    {
        return $productId === null ? 'row:'.$itemId : $productId.':'.($variantId ?? 0).($choice === null || $choice === '' ? '' : ':'.$choice);
    }

    /**
     * The sellable unit of a position (a product without variants or the variant), null when it is gone.
     *
     * @param  array{item: OrderItem|null, productId: int|null, variantId: int|null, qty: int, price: int|null, recalculate: bool, choice: array<int, int>}  $request
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, ProductVariant>  $variants
     */
    private function unit(array $request, Collection $products, Collection $variants): Product|ProductVariant|null
    {
        $item = $request['item'];

        if ($request['productId'] === null) {
            return null;
        }

        $product = $products->get($request['productId']);

        if ($product === null) {
            throw new SalesException(__('order_edit.errors.product_missing'));
        }

        $variant = $request['variantId'] === null ? null : $variants->get($request['variantId']);

        if ($item === null) {
            // OE-13: a new position is an active product (and an active variant of it); an inactive one that is in the order stays editable.
            if ($product->trashed() || ! $product->is_active) {
                throw new SalesException(__('order_edit.errors.product_inactive', ['name' => $product->name]));
            }

            if ($product->has_variants) {
                if ($request['variantId'] === null) {
                    throw new SalesException(__('variant_storefront.errors.required', ['name' => $product->name]));
                }

                if ($variant === null || (int) $variant->product_id !== (int) $product->id || $variant->trashed() || ! $variant->is_active) {
                    throw new SalesException(__('variant_storefront.errors.unavailable', ['name' => $product->name]));
                }
            } elseif ($request['variantId'] !== null) {
                throw new SalesException(__('order_edit.errors.variant_mismatch', ['name' => $product->name]));
            }
        }

        return $variant ?? ($request['variantId'] === null ? $product : null);
    }

    /**
     * One position after the edit: quantity, price and where the price comes from (OE-03).
     *
     * @param  array{item: OrderItem|null, productId: int|null, variantId: int|null, qty: int, price: int|null, recalculate: bool, choice: array<int, int>}  $request
     */
    private function line(array $request, Product|ProductVariant|null $unit, ?Product $product, CustomerGroup $group, ?PriceBook $book, bool $canPrices): PlannedLine
    {
        $item = $request['item'];
        $variant = $unit instanceof ProductVariant ? $unit : null;
        $qty = $request['qty'];
        $name = $item !== null ? $item->name : ($product->name ?? '');
        $variantLabel = null;
        $label = $item !== null ? $item->displayName() : $this->snapshotName($product, $variant, $variantLabel);

        if ($qty < 1 || $qty > QtyLimit::MAX) {
            throw new SalesException(__('order_edit.errors.qty_invalid', ['name' => $label, 'max' => QtyLimit::MAX]));
        }

        if ($request['price'] !== null && $request['price'] < 0) {
            throw new SalesException(__('order_edit.errors.price_invalid', ['name' => $label]));
        }

        $resolved = $unit === null ? null : $this->resolver->resolve($unit, $group, $qty, $book);

        if ($item === null) {
            if ($resolved === null || $product === null) {
                throw new SalesException(__('order_edit.errors.product_missing'));
            }

            // OE-11: adding a «Цена по запросу» position is naming its price, whatever amount arrives.
            if ($product->price_on_request) {
                $this->assertMayPrice($canPrices);
            }

            if ($request['price'] !== null && $request['price'] !== $resolved->unitPrice) {
                $this->assertMayPrice($canPrices);

                return new PlannedLine(null, $product, $variant, $qty, $request['price'], PriceSource::Manual, null, $resolved->retailPrice, 0, null, $name, $label, $variantLabel);
            }

            if ($product->price_on_request && ($request['price'] === null)) {
                // «Цена по запросу»: the price list has no price, the manager must type one.
                throw new SalesException(__('order_edit.errors.price_required', ['name' => $label]));
            }

            return new PlannedLine(null, $product, $variant, $qty, $resolved->unitPrice, $resolved->source, $resolved->tierMinQty, $resolved->retailPrice, 0, null, $name, $label, $variantLabel, $resolved->priceListId, $resolved->priceListName);
        }

        $oldPrice = $item->price === null ? 0 : Money::fromRubles($item->price);
        $retail = $item->retail_price === null ? null : Money::fromRubles($item->retail_price);

        if ($request['recalculate']) {
            $this->assertMayPrice($canPrices);

            if ($resolved === null) {
                throw new SalesException(__('order_edit.errors.product_missing'));
            }

            return new PlannedLine($item, $product, $variant, $qty, $resolved->unitPrice, $resolved->source, $resolved->tierMinQty, $resolved->retailPrice, $item->qty, $oldPrice, $name, $label, null, $resolved->priceListId, $resolved->priceListName);
        }

        if ($request['price'] !== null && $request['price'] !== $oldPrice) {
            $this->assertMayPrice($canPrices);

            return new PlannedLine($item, $product, $variant, $qty, $request['price'], PriceSource::Manual, null, $retail, $item->qty, $oldPrice, $name, $label);
        }

        // OE-03: a changed quantity keeps the stored price.
        return new PlannedLine($item, $product, $variant, $qty, $oldPrice, $item->price_source, $item->tier_min_qty, $retail, $item->qty, $oldPrice, $name, $label, null, $item->price_list_id, $item->price_list_name);
    }

    private function snapshotName(?Product $product, ?ProductVariant $variant, ?string &$variantLabel = null): string
    {
        if ($product === null) {
            return '';
        }

        $snapshot = $this->snapshots->for($product, $variant);
        $variantLabel = $snapshot['variant_label'];

        return $snapshot['variant_label'] !== null ? $snapshot['name'].' ('.$snapshot['variant_label'].')' : $snapshot['name'];
    }

    /**
     * @throws AuthorizationException
     */
    private function assertMayPrice(bool $canPrices): void
    {
        if (! $canPrices) {
            throw new AuthorizationException(__('order_edit.errors.prices_forbidden'));
        }
    }

    private function planStock(EditPlan $plan): void
    {
        foreach ($plan->lines as $index => $line) {
            // BN-10: a bundle line has no stock of its own; its components follow.
            if ($line->product === null || $line->bundle !== null) {
                continue;
            }

            $plan->stockChanges[] = new StockChange($index, $line->product->id, $line->variant?->id, $line->oldQty, $line->qty, $line->item->stock_applied_qty ?? 0);
        }

        foreach ($plan->removed as $item) {
            if ($item->product_id === null || $item->is_bundle) {
                continue;
            }

            $plan->stockChanges[] = new StockChange('r'.$item->id, (int) $item->product_id, $item->variant_id, $item->qty, 0, $item->stock_applied_qty);
        }

        array_push($plan->stockChanges, ...$this->bundles->stockChanges($plan));
    }

    /**
     * Totals in kopecks (OE-06, DS-19): items, automatic discounts and promo (recalculated on the new rows), delivery, the
     * manager's discount.
     */
    private function planTotals(Order $order, EditData $data, EditPlan $plan, CustomerGroup $group, bool $canPrices, User $actor, ?Closure $pricing = null): void
    {
        $plan->oldItemsTotal = $order->items_total === null ? 0 : Money::fromRubles($order->items_total);
        $plan->oldTotal = $order->total === null ? 0 : Money::fromRubles($order->total);
        $plan->oldPromoDiscount = Money::fromRubles((string) $order->promo_discount);
        $plan->newItemsTotal = array_sum(array_map(fn (PlannedLine $line): int => $line->total(), $plan->lines));

        if ($data->deliveryPrice < 0 || $data->manualDiscount < 0) {
            throw new SalesException(__('order_edit.errors.amount_invalid'));
        }

        $plan->deliveryPrice = $data->deliveryPrice;
        $plan->manualDiscount = $data->manualDiscount;

        if ($data->manualDiscount !== Money::fromRubles((string) $order->manual_discount)) {
            $this->assertMayPrice($canPrices);
        }

        $itemsChanged = $plan->removed !== [];

        foreach ($plan->lines as $line) {
            $itemsChanged = $itemsChanged || $line->isNew() || $line->qty !== $line->oldQty || $line->priceChanged();
        }

        $this->planAutoDiscounts($order, $data, $plan, $group, $canPrices, $itemsChanged);
        $discountsChanged = $itemsChanged || $plan->autoToggled;

        if ($order->promo_code !== null && $order->promo_code !== '' && ($order->promo_code_id === null || ! $discountsChanged)) {
            // The code was deleted after the order was placed (it cannot be evaluated), or the positions are as they were
            // (a re-save must not move the discount): the stored discount stays, capped by the items total.
            $plan->promoKept = true;
            $plan->promoDiscount = min($plan->oldPromoDiscount, $plan->newItemsTotal);

            foreach ($plan->lines as $line) {
                $line->promoDiscount = $line->item === null ? 0 : Money::fromRubles((string) $line->item->promo_discount);
            }
        } elseif ($order->promo_code_id !== null) {
            $promoLines = [];

            foreach ($plan->lines as $index => $line) {
                if ($line->product === null) {
                    continue;
                }

                $promoLines[] = PromoLine::make($index, $line->product, $line->variant?->id, $line->qty, $line->price, $this->promoOldPrice($line, $group))->withAutoDiscount($line->autoDiscount);
            }

            $plan->promo = $this->promos->recalculateForOrder($order, $promoLines);
            $plan->promoDiscount = $plan->promo->discount;

            foreach ($plan->lines as $index => $line) {
                $line->promoDiscount = $plan->promo->discountFor($index);
            }
        }

        if ($pricing !== null) {
            $pricing($plan, $group);
        }

        $this->bundles->allocate($plan);
        $this->assertDiscountFitsGoods($order, $plan, $discountsChanged, $canPrices);
        $this->planPoints($order, $data, $plan, $discountsChanged, $actor);

        $plan->newTotal = max(0, $plan->newItemsTotal - $plan->autoDiscount - $plan->promoDiscount - $plan->manualDiscount - $plan->points * 100 + $plan->deliveryPrice);
    }

    /**
     * The manager's discount takes money off the goods only: not more than they cost after the automatic discounts and
     * the promo code, so it never pays the delivery. A larger one saved earlier is left alone until the discount or the
     * goods change.
     *
     * @throws SalesException
     */
    private function assertDiscountFitsGoods(Order $order, EditPlan $plan, bool $discountsChanged, bool $canPrices): void
    {
        $left = max(0, $plan->newItemsTotal - $plan->autoDiscount - $plan->promoDiscount);

        if ($plan->manualDiscount > $left && ($discountsChanged || $plan->manualDiscount !== Money::fromRubles((string) $order->manual_discount))) {
            // Without the price right the discount cannot be lowered: the message says who can.
            $key = $canPrices ? 'order_edit.errors.discount_exceeds_goods' : 'order_edit.errors.discount_exceeds_goods_no_right';

            throw new SalesException(__($key, ['max' => Money::format($left)]));
        }
    }

    /**
     * LP-17: the points after the promo code; nothing for an order without them and without a request for them.
     */
    private function planPoints(Order $order, EditData $data, EditPlan $plan, bool $discountsChanged, User $actor): void
    {
        $plan->oldPoints = $order->exists ? LoyaltyPayments::points($order) : 0;

        // A new order takes its points once it is stored.
        if (! $order->exists || ($plan->oldPoints === 0 && ($data->points === null || $data->points === 0))) {
            return;
        }

        $rests = [];

        foreach ($plan->lines as $index => $line) {
            $rests[$index] = max(0, $line->total() - $line->autoDiscount - $line->promoDiscount);
        }

        $loyalty = app(LoyaltyPayments::class);
        // LP-12: a new manual discount lowers what the goods can take.
        $discountsChanged = $discountsChanged || $plan->manualDiscount !== Money::fromRubles((string) $order->manual_discount);
        $plan->points = $loyalty->editorPoints($order, $rests, $plan->promoDiscount, $plan->manualDiscount, $discountsChanged, $data->points, $actor);

        if (! $discountsChanged && $plan->points === $plan->oldPoints) {
            foreach ($plan->lines as $line) {
                $line->pointsDiscount = $line->item === null ? 0 : Money::fromRubles((string) $line->item->points_discount);
            }

            return;
        }

        foreach ($loyalty->shares($rests, $plan->points) as $index => $share) {
            $plan->lines[$index]->pointsDiscount = $share;
        }
    }

    /**
     * DS-19: only the rules already on the order (`order_discounts`), with their current parameters, and only when the
     * items or the checkbox changed. The period, the activity, the group, the channel and the switch are not checked:
     * the discount was promised. A rule that no longer holds keeps its row with a zero amount.
     */
    private function planAutoDiscounts(Order $order, EditData $data, EditPlan $plan, CustomerGroup $group, bool $canPrices, bool $itemsChanged): void
    {
        $plan->oldAutoDiscount = Money::fromRubles((string) $order->auto_discount);
        /** @var Collection<int, OrderDiscount> $rows */
        $rows = $order->exists && $this->mayHaveDiscounts($order) ? $order->discounts()->get() : new Collection;

        if ($rows->isEmpty()) {
            return;
        }

        $enabled = ! $order->auto_discount_disabled;
        $wanted = $data->autoDiscounts ?? $enabled;
        $plan->autoToggled = $wanted !== $enabled;

        if ($plan->autoToggled) {
            $this->assertMayPrice($canPrices);
            $plan->orderFields['auto_discount_disabled'] = ! $wanted;
        }

        if (! $wanted) {
            foreach ($rows as $row) {
                $plan->discountRows[$row->id] = ['amount' => 0, 'rule' => null];
            }

            return;
        }

        // Nothing changed: keep.
        if (! $itemsChanged && ! $plan->autoToggled) {
            foreach ($plan->lines as $line) {
                $line->autoDiscount = $line->item === null ? 0 : min(Money::fromRubles((string) $line->item->auto_discount), $line->total());
                $plan->autoDiscount += $line->autoDiscount;
            }

            return;
        }

        $rules = DiscountRule::query()->whereKey($rows->pluck('discount_rule_id')->all())->with(['targets', 'groups'])->get()
            ->map(fn (DiscountRule $rule) => $this->discountRules->fromModel($rule))->all();
        $lines = [];

        foreach ($plan->lines as $index => $line) {
            $lines[] = new DiscountLine(
                $index,
                $line->product->id ?? 0,
                $line->variant?->id,
                $line->product?->category_id,
                $line->product?->brand,
                $line->qty,
                $line->price,
                $this->promoOldPrice($line, $group) !== null,
                $line->product === null || $line->source === PriceSource::Manual,
                $this->costOf($line),
            );
        }

        $result = $this->engine->evaluate($lines, array_values($rules), $this->autoDiscounts->context($order->customer_group_id, $order->channel, ignoreGates: true));
        $amounts = [];

        $units = [];

        foreach ($result->rules as $applied) {
            $amounts[$applied->rule->id] = $applied->amount;
            $units[$applied->rule->id] = $applied->units;
        }

        foreach ($plan->lines as $index => $line) {
            $line->autoDiscount = $result->lineFor($index);
        }

        $byId = [];

        foreach ($rules as $rule) {
            $byId[$rule->id] = $rule;
        }

        foreach ($rows as $row) {
            $rule = $byId[$row->discount_rule_id] ?? null;
            $plan->discountRows[$row->id] = $rule === null
                ? ['amount' => $this->keepOrphanDiscount($plan, Money::fromRubles($row->amount)), 'rule' => null]
                : ['amount' => $amounts[$rule->id] ?? 0, 'rule' => $rule, 'units' => $units[$rule->id] ?? null];
        }

        $plan->autoDiscount = array_sum(array_map(fn (PlannedLine $line): int => $line->autoDiscount, $plan->lines));
    }

    /** NF-89: with the feature off, an order that never had a discount is not asked for its rules. */
    public function mayHaveDiscounts(Order $order): bool
    {
        return $this->autoDiscounts->enabled() || $order->auto_discount_disabled
            || Money::fromRubles((string) $order->auto_discount) > 0;
    }

    /**
     * DS-19: the rule of a snapshot row is gone and cannot be calculated: its amount stays. It goes back to the rows that
     * held a discount (as much as each held), the rest to what is left of the others; never more than a row has left.
     * Rows with a manager price take none.
     *
     * @return int the kopecks placed, at most `$amount`
     */
    private function keepOrphanDiscount(EditPlan $plan, int $amount): int
    {
        $held = [];
        $room = [];

        foreach ($plan->lines as $index => $line) {
            if ($line->source === PriceSource::Manual) {
                continue;
            }

            $room[$index] = $line->total() - $line->autoDiscount;
            $before = $line->item === null ? 0 : Money::fromRubles((string) $line->item->auto_discount);
            $held[$index] = max(0, min($room[$index], $before - $line->autoDiscount));
        }

        $placed = 0;

        foreach ([$held, null] as $bases) {
            $bases ??= $room;
            $shares = array_combine(array_keys($bases), DiscountMath::fixedShares(array_values($bases), $amount - $placed));

            foreach ($shares as $index => $share) {
                $plan->lines[$index]->autoDiscount += $share;
                $room[$index] -= $share;
                $placed += $share;
            }
        }

        return $placed;
    }

    /**
     * PM-05: the price before the shop's own promotion, when the line is still sold at the price list price of its group.
     * Of a bundle it is the sum of its parts whatever its list price is now (BN-21): a calculated price follows the
     * components, and the stored line must not lose its «discounted» mark for that.
     */
    private function promoOldPrice(PlannedLine $line, CustomerGroup $group): ?int
    {
        if ($line->source === PriceSource::Manual || $line->product === null) {
            return null;
        }

        // CP-04: a line sold at a contract price is discounted, whatever its list says now.
        if ($line->source === PriceSource::Contract) {
            return $line->price;
        }

        if ($line->bundle !== null) {
            return $this->bundles->oldPrice($line->bundle, $line->price);
        }

        $unit = $line->variant ?? $line->product;
        $resolved = $this->resolver->resolve($unit, $group, $line->qty);

        // A line sold at an ordinary price is not turned into a contract one by a price list that matches it.
        return $this->isListPrice($line, $resolved) && ! $resolved->isContract() ? PromoLine::oldPriceOf($resolved) : null;
    }

    private function isListPrice(PlannedLine $line, ResolvedPrice $resolved): bool
    {
        return $resolved->unitPrice === $line->price;
    }

    /**
     * The order columns that change (contacts, delivery, discount, totals) and their log rows (OE-07).
     */
    private function planFields(Order $order, EditData $data, EditPlan $plan, bool $canPrices, bool $creating): void
    {
        $name = trim($data->customerName);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new SalesException(__('order_edit.errors.name_invalid'));
        }

        $phone = $data->customerPhone === $order->customer_phone
            ? $order->customer_phone
            : (PhoneNormalizer::normalize($data->customerPhone) ?? throw new SalesException(__('order_edit.errors.phone_invalid')));

        $email = $this->blankToNull($data->customerEmail);

        if ($email !== null && $email !== $order->customer_email) {
            $email = EmailNormalizer::normalize($email) ?? throw new SalesException(__('order_edit.errors.email_invalid'));
        }

        $method = $this->blankToNull($data->deliveryMethod);

        if (($method !== null && mb_strlen($method) > 255) || mb_strlen((string) $data->deliveryAddress) > 2000 || mb_strlen((string) $data->customerComment) > 5000 || mb_strlen((string) $data->managerComment) > 5000) {
            throw new SalesException(__('order_edit.errors.too_long'));
        }

        // Column => [new value, change kind, whether it is money (kopecks compared)].
        $fields = [
            'customer_name' => [$name, OrderChangeKind::Field],
            'customer_phone' => [$phone, OrderChangeKind::Field],
            'customer_email' => [$email, OrderChangeKind::Field],
            'customer_comment' => [$this->blankToNull($data->customerComment), OrderChangeKind::Field],
            'manager_comment' => [$this->blankToNull($data->managerComment), OrderChangeKind::Field],
            'delivery_method' => [$method, OrderChangeKind::Delivery],
            'delivery_address' => [$this->blankToNull($data->deliveryAddress), OrderChangeKind::Delivery],
        ];

        foreach ($fields as $column => [$new, $kind]) {
            $old = $order->{$column};

            if ($creating || $old !== $new) {
                $plan->orderFields[$column] = $new;
            }

            // PV-13: the verification belonged to the old number; a number that normalizes the same keeps it.
            if (! $creating && $column === 'customer_phone' && $old !== $new) {
                $plan->orderFields['phone_verified'] = false;
            }

            if (! $creating && $old !== $new) {
                $plan->changes[] = new PlannedChange($kind, $column, null, null, $old, $new);
            }
        }

        $money = [
            'delivery_price' => [$plan->deliveryPrice, Money::fromRubles($order->delivery_price), OrderChangeKind::Delivery],
            'manual_discount' => [$plan->manualDiscount, Money::fromRubles((string) $order->manual_discount), OrderChangeKind::Discount],
            'auto_discount' => [$plan->autoDiscount, $plan->oldAutoDiscount, OrderChangeKind::Discount],
            'promo_discount' => [$plan->promoDiscount, $plan->oldPromoDiscount, OrderChangeKind::Discount],
            'items_total' => [$plan->newItemsTotal, $plan->oldItemsTotal, OrderChangeKind::Field],
            'total' => [$plan->newTotal, $plan->oldTotal, OrderChangeKind::Field],
        ];

        if ($plan->points > 0 || $plan->oldPoints > 0) {
            $money['points_discount'] = [$plan->points * 100, $plan->oldPoints * 100, OrderChangeKind::Discount];
        }

        foreach ($money as $column => [$new, $old, $kind]) {
            $plan->orderFields[$column] = Money::toRubles($new);

            if (! $creating && $new !== $old) {
                $plan->changes[] = new PlannedChange($kind, $column, null, null, Money::toRubles($old), Money::toRubles($new));
            }
        }
    }

    /**
     * The log rows of the positions: added, removed, quantity and price changed (OE-07).
     */
    private function planItemChanges(EditPlan $plan): void
    {
        foreach ($plan->removed as $item) {
            $plan->changes[] = new PlannedChange(
                OrderChangeKind::ItemRemoved,
                null,
                $item->id,
                $this->itemLabel($item->displayName().$this->compositionText($plan->removedBundles[$item->id] ?? null), $item->sku),
                $this->lineText($item->qty, $item->price === null ? 0 : Money::fromRubles($item->price)),
                null,
            );
        }

        foreach ($plan->lines as $line) {
            // BN-41: one record for a bundle line, its components named.
            $label = $this->itemLabel($line->label.$this->compositionText($line->bundle), $line->item->sku ?? $line->variant->sku ?? $line->product->sku ?? '');

            if ($line->isNew()) {
                $plan->changes[] = new PlannedChange(OrderChangeKind::ItemAdded, null, null, $label, null, $this->lineText($line->qty, $line->price));

                continue;
            }

            if ($line->qty !== $line->oldQty) {
                $plan->changes[] = new PlannedChange(OrderChangeKind::ItemQty, 'qty', $line->item?->id, $label, (string) $line->oldQty, (string) $line->qty);
            }

            if ($line->priceChanged()) {
                $plan->changes[] = new PlannedChange(OrderChangeKind::ItemPrice, 'price', $line->item?->id, $label, Money::toRubles((int) $line->oldPrice), Money::toRubles($line->price));
            }
        }
    }

    private function compositionText(?PlannedBundle $bundle): string
    {
        return $bundle === null ? '' : ' ['.$bundle->text().']';
    }

    private function lineText(int $qty, int $price): string
    {
        return $qty.' × '.Money::toRubles($price);
    }

    private function itemLabel(string $name, string $sku): string
    {
        return Str::limit($sku === '' ? $name : $name.' · '.$sku, 600, '');
    }

    /**
     * Attaches the stock effects to the lines, adds the stock rows of the log and the warnings (OE-10).
     */
    private function finish(Order $order, EditPlan $plan, bool $showCost = true): void
    {
        foreach ($plan->lines as $index => $line) {
            $line->effect = $plan->effectFor($index);
        }

        $column = $order->type === OrderType::Reservation ? 'reserved_qty' : 'stock_qty';

        /** @var array<string, array{itemId: int|null, label: string, parts: list<string>}> $bundles */
        $bundles = [];

        foreach ($plan->effects as $effect) {
            $delta = $order->type === OrderType::Reservation ? $effect->reservedDelta : $effect->stockDelta;

            if ($delta === 0) {
                continue;
            }

            if (EditorBundles::isBundleKey($effect->key)) {
                [$kind, $at] = explode(':', (string) $effect->key);
                $line = $kind === 'b' ? $plan->lines[(int) $at] : null;
                $removed = $kind === 'x' ? collect($plan->removed)->firstWhere('id', (int) $at) : null;
                $bundles[$kind.$at] ??= [
                    'itemId' => $line === null ? $removed?->id : $line->item?->id,
                    'label' => $this->itemLabel($line === null ? (string) $removed?->displayName() : $line->label, $line === null ? (string) $removed?->sku : ($line->item->sku ?? $line->product->sku ?? '')),
                    'parts' => [],
                ];
                $bundles[$kind.$at]['parts'][] = $effect->name.' '.($delta > 0 ? '+' : '').$delta;

                continue;
            }

            $itemId = null;
            $label = $effect->name;

            if (is_string($effect->key)) {
                $removed = collect($plan->removed)->firstWhere('id', (int) substr($effect->key, 1));
                $itemId = $removed?->id;
                $label = $removed !== null ? $this->itemLabel($removed->displayName(), $removed->sku) : $label;
            } elseif (isset($plan->lines[$effect->key])) {
                $line = $plan->lines[$effect->key];
                $itemId = $line->item?->id;
                $label = $this->itemLabel($line->label, $line->item->sku ?? $line->variant->sku ?? $line->product->sku ?? '');
            }

            $plan->changes[] = new PlannedChange(OrderChangeKind::Stock, $column, $itemId, $label, null, ($delta > 0 ? '+' : '').$delta);
        }

        foreach ($bundles as $row) {
            $plan->changes[] = new PlannedChange(OrderChangeKind::Stock, $column, $row['itemId'], $row['label'], null, implode('; ', $row['parts']));
        }

        $this->warn($plan, $showCost);
    }

    /**
     * OE-10 warnings: a price below the purchase price, a discount above the threshold, an unavailable quantity.
     */
    private function warn(EditPlan $plan, bool $showCost): void
    {
        foreach ($plan->lines as $line) {
            // DO-09: on a manual order the purchase price is only shown to those who may change prices.
            if (! $showCost || (! $line->isNew() && ! $line->priceChanged())) {
                continue;
            }

            $cost = $this->costOf($line);

            if ($cost !== null && $cost > $line->price) {
                $plan->warnings[] = __('order_edit.warnings.below_cost', ['name' => $line->label, 'price' => Money::format($line->price), 'cost' => Money::format($cost)]);
            }
        }

        $threshold = $this->notifications->order_discount_warning_percent;

        // DS-19: the warning counts the three discounts together.
        $discount = $plan->autoDiscount + $plan->promoDiscount + $plan->manualDiscount;

        if ($threshold > 0 && $discount > 0 && $plan->newItemsTotal > 0 && $discount * 100 > $plan->newItemsTotal * $threshold) {
            $plan->warnings[] = __('order_edit.warnings.big_discount', ['percent' => $threshold]);
        }

        foreach ($plan->effects as $effect) {
            if ($effect->shortage === null) {
                continue;
            }

            if (is_string($effect->key) && str_starts_with($effect->key, 'b:')) {
                $plan->warnings[] = __('bundles.checkout.short', ['bundle' => $plan->lines[(int) explode(':', $effect->key)[1]]->label, 'name' => $effect->name, 'available' => $effect->shortage]);

                continue;
            }

            $plan->warnings[] = __('sales.errors.insufficient_stock', ['name' => $effect->name, 'available' => $effect->shortage]);
        }
    }

    /**
     * Writes positions, order columns and the promo redemption (24.5: «update order_items, orders fields»).
     */
    private function persist(Order $order, EditPlan $plan): void
    {
        if ($plan->removed !== []) {
            OrderItem::query()->whereKey(array_map(fn (OrderItem $item): int => $item->id, $plan->removed))->delete();
        }

        $saved = [];

        foreach ($plan->lines as $index => $line) {
            $item = $line->item ?? new OrderItem;

            if ($line->isNew()) {
                $product = $line->product ?? throw new SalesException(__('order_edit.errors.product_missing'));
                $item->forceFill($this->snapshots->for($product, $line->variant) + $this->snapshots->measures($product, $line->variant) + ['order_id' => $order->id]);

                if ($line->bundle !== null) {
                    $item->forceFill(['is_bundle' => true, 'cost_price' => $line->bundle->cost === null ? null : Money::toRubles($line->bundle->cost),
                        ...($line->bundle->choice === '' ? [] : ['bundle_choice' => $line->bundle->choice])]);
                }
            }

            $item->forceFill([
                'qty' => $line->qty,
                'price' => Money::toRubles($line->price),
                'total' => Money::toRubles($line->total()),
                'price_source' => $line->source,
                ...($line->priceListId === null && $item->price_list_name === null ? [] : ['price_list_id' => $line->priceListId, 'price_list_name' => $line->priceListName]),
                'tier_min_qty' => $line->tierMinQty,
                'retail_price' => $line->retailPrice === null ? null : Money::toRubles($line->retailPrice),
                'auto_discount' => Money::toRubles($line->autoDiscount),
                'promo_discount' => Money::toRubles($line->promoDiscount),
                ...($plan->points > 0 || $plan->oldPoints > 0 ? ['points_discount' => Money::toRubles($line->pointsDiscount)] : []),
                'stock_applied_qty' => $line->bundle !== null
                    ? $this->bundles->appliedBundles($plan, $index)
                    : ($plan->effectFor($index)->appliedQty ?? min($item->stock_applied_qty ?? 0, $line->qty)),
            ])->save();
            $saved[$index] = $item;
        }

        $this->bundles->persist($plan, $saved);

        $order->forceFill($plan->orderFields)->save();

        // GC-13, GC-20: money due again after the certificate covered the order: its method comes back.
        if ($order->gift_certificate_id !== null) {
            app(CertificatePayments::class)->syncMethod($order);
        }

        $this->deliveryEditor->apply($order, $plan);

        foreach ($plan->discountRows as $rowId => $row) {
            $values = ['amount' => Money::toRubles($row['amount'])];

            // DS-19: after a recalculation the snapshot describes the rule that gave the amount.
            if ($row['rule'] !== null) {
                $values += ['name' => $row['rule']->name(), 'type' => $row['rule']->type->value, 'value' => $row['rule']->rawValue];

                if ($row['rule']->type === DiscountRuleType::Together) {
                    $values['units'] = $row['units'] ?? 0;
                }
            }

            OrderDiscount::query()->whereKey($rowId)->update($values);
        }

        // DS-20: the snapshot of the rules of a new manual order.
        foreach ($plan->discounts->rules ?? [] as $position => $applied) {
            $order->discounts()->create([
                'discount_rule_id' => $applied->rule->id,
                'name' => $applied->rule->name(),
                'type' => $applied->rule->type,
                'value' => $applied->rule->rawValue,
                'amount' => Money::toRubles($applied->amount),
                'position' => $position,
                // Written only for «together» rules: the insert of the others is as before.
                ...($applied->units === null ? [] : ['units' => $applied->units]),
            ]);
        }

        // PS-03: a new total moves the status of a marked order (also while the switch is off, so the data stays true).
        if ($order->payment_status !== PaymentStatus::Unpaid || $order->gift_certificate_id !== null) {
            app(PaymentLedger::class)->sync($order);
        }

        if ($order->promo_code_id !== null) {
            PromoRedemption::query()
                ->where('order_id', $order->id)
                ->whereNull('released_at')
                ->update(['discount_amount' => Money::toRubles($plan->promoDiscount)]);
        }
    }

    private function writeLog(Order $order, EditPlan $plan, string $batch, User $actor): void
    {
        $now = now();

        foreach ($plan->changes as $change) {
            OrderChange::query()->create([
                'order_id' => $order->id,
                'batch_uuid' => $batch,
                'kind' => $change->kind,
                'field' => $change->field,
                'order_item_id' => $change->itemId,
                'item_label' => $change->label,
                'old_value' => $change->old,
                'new_value' => $change->new,
                'user_id' => $actor->id,
                'created_at' => $now,
            ]);
        }
    }

    /**
     * The optimistic lock (OE-08): the version moves only when it is still the one the form was opened with.
     *
     * @throws ConcurrentEditException
     */
    private function bumpVersion(Order $order, int $expectedVersion, User $actor): void
    {
        $affected = DB::table('orders')
            ->where('id', $order->id)
            ->where('version', $expectedVersion)
            ->update(['version' => $expectedVersion + 1, 'updated_by_user_id' => $actor->id, 'updated_at' => now()]);

        if ($affected !== 1) {
            throw new ConcurrentEditException($actor->name, now());
        }
    }

    /**
     * How a stock effect reads in the preview (OE-10): «−2 со склада», «снять 1 из резерва», «под заказ: 1», or null.
     */
    public static function stockNote(StockEffect $effect, OrderType $type, int $qty): ?string
    {
        $parts = [];

        if ($type === OrderType::Reservation) {
            if ($effect->reservedDelta > 0) {
                $parts[] = __('order_edit.stock.hold', ['qty' => $effect->reservedDelta]);
            } elseif ($effect->reservedDelta < 0) {
                $parts[] = __('order_edit.stock.release', ['qty' => abs($effect->reservedDelta)]);
            }
        } elseif ($effect->stockDelta < 0) {
            $parts[] = __('order_edit.stock.deduct', ['qty' => abs($effect->stockDelta)]);
        } elseif ($effect->stockDelta > 0) {
            $parts[] = __('order_edit.stock.restore', ['qty' => $effect->stockDelta]);
        }

        if ($effect->tracked && $effect->appliedQty < $qty) {
            $parts[] = __('order_edit.stock.backorder', ['qty' => $qty - $effect->appliedQty]);
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
