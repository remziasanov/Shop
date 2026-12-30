<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AgeRestriction;
use App\Enums\ConsentSource;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\ReturnState;
use App\Enums\ShipmentState;
use App\Events\OrderChangedForReports;
use App\Services\Segments\CustomerStatsCalculator;
use App\Services\Stock\StockService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Customer request: order, reservation or inquiry (TZ 6.9). Items hold a snapshot of the products (principle 4).
 * Money columns are decimal(12,2) strings; use {@see Money} for arithmetic.
 * Everything is written by `OrderService`, so only data columns are fillable.
 *
 * @property int $id
 * @property string $uuid
 * @property string $number
 * @property OrderType $type
 * @property OrderStatus $status
 * @property string $customer_name
 * @property string $customer_phone
 * @property string|null $customer_email
 * @property string|null $delivery_method name of the chosen delivery method (snapshot)
 * @property string|null $delivery_address
 * @property string $delivery_price
 * @property string|null $payment_method name of the chosen payment method (snapshot)
 * @property string|null $items_total
 * @property string|null $total
 * @property string|null $customer_comment
 * @property string|null $manager_comment
 * @property CarbonInterface|null $reserved_until
 * @property CarbonInterface|null $desired_date
 * @property CarbonInterface $consent_at
 * @property string $consent_ip
 * @property string|null $user_agent
 * @property bool $stock_applied
 * @property AgeRestriction|null $age_confirmed_level age the customer confirmed at checkout (AG-11)
 * @property int|null $customer_id the signed-in customer who placed the request; null for a guest (CA-14, CA-26)
 * @property int|null $customer_group_id snapshot of the customer's group at that moment (CA-26)
 * @property string|null $customer_group_name name of that group (survives a later change or deletion of the group)
 * @property array<string, mixed>|null $payer_snapshot payer requisites at the moment of the order (CX-10); null = none, use the current ones
 * @property CarbonInterface|null $expiring_notified_at
 * @property int|null $promo_code_id PM-18: the promo code of the order (null once the code is deleted)
 * @property string|null $promo_code PM-18: snapshot of the code text
 * @property string $promo_discount PM-18: discount of the promo code (decimal string)
 * @property string $manual_discount discount typed in by a manager (decimal string)
 * @property int|null $promo_link_id PM-24: the promo link the order is attributed to (last click)
 * @property int|null $related_order_id MR-05: the other request (order or reservation) of the same checkout
 * @property bool $reserved_via_cart MR-12: a reservation made from the cart
 * @property int $version OE-08: optimistic lock of the order editor, moved by every edit and status change
 * @property OrderChannel $channel TM-14: web, pwa or telegram
 * @property bool $phone_verified PV-08: snapshot at checkout, the phone was verified in the session for this purpose
 * @property int|null $telegram_account_id TM-05
 * @property int|null $source_order_id OE-12: the inquiry this order was created from
 * @property int|null $updated_by_user_id the staff member of the last edit or status change (OE-08)
 * @property int|null $manager_id RP-12: the responsible staff member (written by services)
 * @property int|null $created_by_user_id DO-03: the staff member who created a manual order
 * @property string|null $manual_source DO-03: «Откуда заказ» of a manual order
 * @property ConsentSource $consent_source DO-07: how the consent was given (`form` for the storefront)
 * @property PaymentStatus $payment_status PS-03: computed from the payment journal by PaymentLedger
 * @property string $paid_amount PS-03 (decimal string)
 * @property CarbonInterface|null $paid_at when the request became fully paid
 * @property string|null $shipping_carrier TR-04: code of the delivery service
 * @property string|null $shipping_carrier_name snapshot of its name
 * @property string|null $tracking_number TR-04
 * @property string|null $tracking_url address typed in for a service without a template
 * @property ReturnState $return_state RT-07: none, partial or full (written by the return service)
 * @property string $returned_amount RT-07: sum of the posted returns (decimal string)
 * @property string $auto_discount DS-18: sum of the automatic discounts (decimal string)
 * @property bool $auto_discount_disabled DS-19: switched off in the editor
 * @property CarbonInterface|null $completed_at RV-26: when the order was completed / the reservation bought
 * @property bool $review_request_allowed RV-27: the buyer ticked «Напомнить оценить покупку»
 * @property CarbonInterface|null $review_request_sent_at RV-28
 * @property string|null $utm_source AN-16: traffic source of the first visit (snapshot, not mass assignable)
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $utm_term
 * @property string|null $utm_content
 * @property string|null $referrer_host
 * @property string|null $landing_path
 * @property CarbonInterface|null $source_seen_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read OrderDelivery|null $delivery
 * @property-read Shipment|null $cardShipment
 * @property-read Collection<int, OrderDiscount> $discounts
 * @property-read Collection<int, Review> $reviews
 * @property-read Collection<int, OrderChange> $editLog
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, OrderPayment> $payments
 * @property-read Collection<int, OrderReturn> $returns
 * @property-read User|null $manager
 * @property-read User|null $createdBy
 * @property-read Collection<int, OrderStatusHistory> $statusHistory
 * @property-read Collection<int, TelegramMessage> $telegramMessages
 * @property int|null $gift_certificate_id GC-15, written by the certificate services only
 * @property string $certificate_amount GC-15: currently paid with the certificate
 * @property string|null $certificate_payment_method GC-13: the method replaced by the certificate
 * @property string $points_discount LP-16
 * @property int $points_held
 * @property int $points_accrued
 * @property CarbonInterface|null $points_accrued_at
 * @property int|null $customer_company_id CO-02: the company the order was placed for
 * @property int|null $credit_account_id CR-02, written by the credit services only
 * @property int|null $credit_term_days snapshot of the payment term (CR-05)
 * @property CarbonInterface|null $payment_due_at
 * @property CarbonInterface|null $credit_reminded_at CR-06
 * @property CarbonInterface|null $credit_overdue_notified_at
 * @property CarbonInterface|null $exchange_exported_at IX-08: the order has been in an export
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, SoftDeletes;

    /** Column defaults, so a new model reads them before it is reloaded. */
    protected $attributes = [
        'consent_source' => 'form',
        'payment_status' => 'unpaid',
        'paid_amount' => '0.00',
        'auto_discount' => '0.00',
        'auto_discount_disabled' => false,
        'review_request_allowed' => false,
        'return_state' => 'none',
        'returned_amount' => '0.00',
    ];

    protected $fillable = [
        'uuid',
        'number',
        'type',
        'status',
        'customer_name',
        'customer_phone',
        'customer_email',
        'delivery_method',
        'delivery_address',
        'delivery_price',
        'payment_method',
        'items_total',
        'total',
        'customer_comment',
        'manager_comment',
        'reserved_until',
        'desired_date',
        'consent_at',
        'consent_ip',
        'user_agent',
        'age_confirmed_level',
        'channel',
        'telegram_account_id',
        'phone_verified',
    ];

    /** NF-133: the order of an anonymized customer; nothing of a parcel may be read or written for it again. */
    public function isErased(): bool
    {
        return $this->customer_phone === '';
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (empty($order->uuid)) {
                $order->uuid = (string) Str::uuid();
            }
        });

        // Safety net (D-051): a raw delete of an active request must not keep its stock held. The normal path
        // is OrderService::delete(), which also writes the history row; this call is then a no-op.
        static::deleting(function (Order $order): void {
            app(StockService::class)->settleForDeletion($order);
        });

        // RP-07: deletion and restoring change the sales of the day of the request.
        static::deleted(fn (Order $order) => DB::afterCommit(fn () => OrderChangedForReports::dispatch($order)));
        static::restored(fn (Order $order) => DB::afterCommit(fn () => OrderChangedForReports::dispatch($order)));
        // SG-06: a row removed for good leaves no trace for the partial recalculation of the customer figures.
        static::forceDeleted(function (Order $order): void {
            if ($order->customer_id !== null) {
                DB::afterCommit(fn () => app(CustomerStatsCalculator::class)->calculate([(int) $order->customer_id]));
            }
        });
    }

    /**
     * GC-15: the certificate that pays (part of) this order; the code columns are never selected.
     *
     * @return BelongsTo<GiftCertificate, $this>
     */
    public function giftCertificate(): BelongsTo
    {
        return $this->belongsTo(GiftCertificate::class)->select(GiftCertificate::LISTED);
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'gift_certificate_id' => 'integer',
            'certificate_amount' => 'decimal:2',
            'points_discount' => 'decimal:2',
            'points_held' => 'integer',
            'points_accrued' => 'integer',
            'points_accrued_at' => 'datetime',
            'customer_company_id' => 'integer',
            'credit_account_id' => 'integer',
            'credit_term_days' => 'integer',
            'payment_due_at' => 'date',
            'credit_reminded_at' => 'datetime',
            'credit_overdue_notified_at' => 'datetime',
            'exchange_exported_at' => 'datetime',
            'type' => OrderType::class,
            'status' => OrderStatus::class,
            'delivery_price' => 'decimal:2',
            'items_total' => 'decimal:2',
            'total' => 'decimal:2',
            'reserved_until' => 'datetime',
            'desired_date' => 'date',
            'consent_at' => 'datetime',
            'stock_applied' => 'boolean',
            'age_confirmed_level' => AgeRestriction::class,
            'channel' => OrderChannel::class,
            'phone_verified' => 'boolean',
            'customer_id' => 'integer',
            'customer_group_id' => 'integer',
            'payer_snapshot' => 'array',
            'expiring_notified_at' => 'datetime',
            'promo_code_id' => 'integer',
            'promo_discount' => 'decimal:2',
            'manual_discount' => 'decimal:2',
            'promo_link_id' => 'integer',
            'related_order_id' => 'integer',
            'reserved_via_cart' => 'boolean',
            'version' => 'integer',
            'source_order_id' => 'integer',
            'updated_by_user_id' => 'integer',
            'source_seen_at' => 'datetime',
            'manager_id' => 'integer',
            'created_by_user_id' => 'integer',
            'consent_source' => ConsentSource::class,
            'payment_status' => PaymentStatus::class,
            'return_state' => ReturnState::class,
            'returned_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'auto_discount' => 'decimal:2',
            'auto_discount_disabled' => 'boolean',
            'completed_at' => 'datetime',
            'review_request_allowed' => 'boolean',
            'review_request_sent_at' => 'datetime',
        ];
    }

    /**
     * The public "Thank you" page is addressed by UUID (SF-47).
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * The customer account the request belongs to (null for guest requests).
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The Telegram account the request was placed from or follows (TM-05, TG-08).
     *
     * @return BelongsTo<TelegramAccount, $this>
     */
    public function telegramAccount(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class);
    }

    /**
     * The order / reservation made by the same checkout (MR-05); null for a single request.
     *
     * @return BelongsTo<Order, $this>
     */
    public function relatedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'related_order_id');
    }

    /**
     * @return BelongsTo<PromoCode, $this>
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * @return BelongsTo<PromoLink, $this>
     */
    public function promoLink(): BelongsTo
    {
        return $this->belongsTo(PromoLink::class);
    }

    /**
     * SH-02: the shipments of the order.
     *
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /**
     * SH-10: the shipment the order card shows — the active one, else the last refused one.
     *
     * @return HasOne<Shipment, $this>
     */
    public function cardShipment(): HasOne
    {
        return $this->hasOne(Shipment::class)->where('state', '!=', ShipmentState::Cancelled->value)->orderByDesc('id');
    }

    /**
     * TK-10: a shipment with a problem nobody has dealt with yet.
     *
     * @return HasOne<Shipment, $this>
     */
    public function problemShipment(): HasOne
    {
        return $this->hasOne(Shipment::class)->whereNotNull('problem')->whereNull('problem_resolved_at');
    }

    /**
     * DL-12: only orders of a zones or carrier method have one.
     *
     * @return HasOne<OrderDelivery, $this>
     */
    public function delivery(): HasOne
    {
        return $this->hasOne(OrderDelivery::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /**
     * BN-37: the composition of a bundle line from its snapshot, «Name × qty» per component; empty for any other line.
     * The first bundle line loads the snapshots of all lines of the request at once; a request without a bundle costs
     * nothing.
     *
     * @return list<string>
     */
    public function partLines(OrderItem $item): array
    {
        if (! $item->is_bundle) {
            return [];
        }

        if ($this->relationLoaded('items')) {
            $this->items->loadMissing('components');
            $item = $this->items->firstWhere('id', $item->id) ?? $item;
        }

        $item->loadMissing('components');

        return array_values($item->components->map(fn (OrderItemComponent $part): string => __('bundles.part_line', ['name' => $part->displayName(), 'qty' => $part->qty]))->all());
    }

    /**
     * DS-18: the automatic discount rules applied to the order, in display order.
     *
     * @return HasMany<OrderDiscount, $this>
     */
    public function discounts(): HasMany
    {
        return $this->hasMany(OrderDiscount::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Reviews written for this order (RV-03).
     *
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * RP-12.
     *
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * DO-03.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * RT-03: the returns of the request, oldest first.
     *
     * @return HasMany<OrderReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class)->orderBy('id');
    }

    /**
     * PS-02: the payment journal, oldest first.
     *
     * @return HasMany<OrderPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->orderBy('id');
    }

    /**
     * @return HasMany<TelegramMessage, $this>
     */
    public function telegramMessages(): HasMany
    {
        return $this->hasMany(TelegramMessage::class);
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * The change log of the order editor (OE-07), oldest first.
     *
     * @return HasMany<OrderChange, $this>
     */
    public function editLog(): HasMany
    {
        return $this->hasMany(OrderChange::class)
            ->where(fn (Builder $query) => $query->whereNull('field')->orWhereNotIn('field', OrderChange::SERVICE_FIELDS))
            ->orderBy('id');
    }

    /**
     * The inquiry this order was created from (OE-12).
     *
     * @return BelongsTo<Order, $this>
     */
    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'source_order_id')->withTrashed();
    }

    /**
     * @param  Builder<Order>  $query
     */
    public function scopeOfType(Builder $query, OrderType $type): void
    {
        $query->where($query->qualifyColumn('type'), $type->value);
    }

    /**
     * Requests in the `new` status (the counter in the admin menu, AD-04).
     *
     * @param  Builder<Order>  $query
     */
    public function scopeNew(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), OrderStatus::New->value);
    }

    /**
     * Active reservations whose term ends within the next `$hours` hours (AD-10, stage 6 notifications).
     *
     * @param  Builder<Order>  $query
     */
    public function scopeExpiringWithin(Builder $query, int $hours): void
    {
        $query->where($query->qualifyColumn('type'), OrderType::Reservation->value)
            ->whereIn($query->qualifyColumn('status'), [OrderStatus::New->value, OrderStatus::Reserved->value])
            ->where($query->qualifyColumn('reserved_until'), '>', now())
            ->where($query->qualifyColumn('reserved_until'), '<=', now()->addHours($hours));
    }

    /**
     * Reservations that are active but past their term (to be expired by the scheduler).
     *
     * @param  Builder<Order>  $query
     */
    public function scopeOverdueReservations(Builder $query): void
    {
        $query->where($query->qualifyColumn('type'), OrderType::Reservation->value)
            ->whereIn($query->qualifyColumn('status'), [OrderStatus::New->value, OrderStatus::Reserved->value])
            ->where($query->qualifyColumn('reserved_until'), '<', now());
    }

    /**
     * CO-02.
     *
     * @return BelongsTo<CustomerCompany, $this>
     */
    public function customerCompany(): BelongsTo
    {
        return $this->belongsTo(CustomerCompany::class, 'customer_company_id');
    }

    /** CO-11: the company of an order placed for one, as its payer snapshot says; null for every other order. */
    public function companyName(): ?string
    {
        if ($this->customer_company_id === null) {
            return null;
        }

        $name = $this->payer_snapshot['company']['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * CR-02.
     *
     * @return BelongsTo<CreditAccount, $this>
     */
    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(CreditAccount::class, 'credit_account_id');
    }

    /**
     * AR-02.
     *
     * @return BelongsToMany<Tag, $this, OrderTag, 'pivot'>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'order_tag')->using(OrderTag::class)->orderBy('tags.position')->orderBy('tags.id');
    }
}
