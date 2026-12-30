<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AgeRestriction;
use App\Enums\AuditAction;
use App\Enums\CarrierCode;
use App\Enums\CarrierService;
use App\Enums\CheckoutChoice;
use App\Enums\CompanyRole;
use App\Enums\DeliveryKind;
use App\Enums\OrderChangeKind;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PromoFailure;
use App\Enums\QuoteMode;
use App\Enums\StatusChangeSource;
use App\Enums\StockMovementReason;
use App\Events\OrderChangedForReports;
use App\Events\OrderCreated;
use App\Events\OrderStatusChanged;
use App\Exceptions\CartChangedException;
use App\Exceptions\ConcurrentEditException;
use App\Exceptions\DeliveryPriceChangedException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\SalesException;
use App\Exceptions\StaleBundleException;
use App\Exceptions\TrackingRequiredException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItemComponent;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeGate;
use App\Services\Analytics\TrafficSource;
use App\Services\B2b\Credit\CreditService;
use App\Services\Bundles\BundleAllocator;
use App\Services\Bundles\BundleAvailability;
use App\Services\Bundles\BundleCartLine;
use App\Services\Bundles\BundleChoice;
use App\Services\Bundles\BundleExpander;
use App\Services\Bundles\BundleExpansion;
use App\Services\Bundles\BundleFeatures;
use App\Services\Bundles\BundleLoader;
use App\Services\Bundles\BundlePart;
use App\Services\Bundles\BundlePricer;
use App\Services\Catalog\CategoryTree;
use App\Services\Certificates\CertificatePayments;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\Membership;
use App\Services\Customers\EmailNormalizer;
use App\Services\Delivery\CheckoutQuotes;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\Destination;
use App\Services\Delivery\OrderDeliveryRecorder;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\ParcelEstimator;
use App\Services\Delivery\PickupPointSearch;
use App\Services\Discounts\AutoDiscounts;
use App\Services\Discounts\DiscountLine;
use App\Services\Discounts\DiscountResult;
use App\Services\Discounts\PromoCombiner;
use App\Services\Loyalty\LoyaltyAccrual;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\PhoneVerification\PhoneVerificationGate;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Services\Pricing\Priceable;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\ResolvedPrice;
use App\Services\Promo\PromoLine;
use App\Services\Promo\PromoRedemptionService;
use App\Services\Promo\PromoResult;
use App\Services\Promo\PromoViewer;
use App\Services\Returns\ReturnService;
use App\Services\Sales\AvailabilityService;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Services\Sales\PaymentOption;
use App\Services\Stock\Stockable;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Services\Variants\OrderItemSnapshot;
use App\Services\Variants\VariantLabel;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use App\Support\Money;
use App\Support\QtyLimit;
use App\Support\TelegramMode;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates and moves requests: orders from the cart (SF-46), reservations (SF-50/51), inquiries (SF-60) and
 * status changes with their stock effects (Appendix B, OR-04/05). Everything runs in one DB transaction;
 * stock goes only through {@see StockService}. Events fire after commit (D-049).
 *
 * Failures are {@see SalesException}s with a Russian message; a changed cart is a {@see CartChangedException}.
 */
final class OrderService
{
    /** Attempts of a creating transaction when the database reports a deadlock (D-053). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly StockService $stock,
        private readonly OrderNumberGenerator $numbers,
        private readonly StatusTransitions $transitions,
        private readonly AvailabilityService $availability,
        private readonly CheckoutMethods $methods,
        private readonly CategoryTree $tree,
        private readonly SalesSettings $settings,
        private readonly AgeGate $age,
        private readonly ViewerContext $viewer,
        private readonly OrderItemSnapshot $snapshots,
        private readonly PriceResolver $resolver,
        private readonly PromoRedemptionService $promos,
        private readonly PhoneVerificationGate $phones,
        private readonly OrderDeskSettings $desk,
        private readonly ShippingCarriers $carriers,
        private readonly AutoDiscounts $autoDiscounts,
        private readonly PromoCombiner $combiner,
        private readonly DeliveryPricing $deliveryPricing,
        private readonly DeliveryFeatures $deliveryFeatures,
        private readonly ParcelEstimator $parcels,
        private readonly OrderDeliveryRecorder $deliveries,
        private readonly CheckoutQuotes $quotes,
        private readonly PickupPointSearch $pickupPoints,
        private readonly BundleExpander $expander,
        private readonly BundleLoader $bundleLoader,
        private readonly BundleAvailability $bundleAvailability,
        private readonly BundlePricer $bundlePricer,
        private readonly BundleAllocator $allocator,
        private readonly BundleFeatures $bundleFeatures,
        private readonly VariantLabel $variantLabels,
        private readonly CertificatePayments $certificates,
        private readonly LoyaltyPayments $loyalty,
        private readonly LoyaltyAccrual $accrual,
        private readonly PaymentLedger $payments,
        private readonly BundleChoice $bundleChoice,
        private readonly CompanyAccess $companies,
        private readonly CreditService $credit,
    ) {}

    /**
     * Checkout of the cart for callers that need one request (SF-46): the order when the cart has an order part,
     * otherwise the reservation. {@see checkoutFromCart()} returns everything that was created.
     *
     * @throws CartChangedException
     * @throws SalesException
     */
    public function createFromCart(Cart $cart, CheckoutData $data): Order
    {
        return $this->checkoutFromCart($cart, $data)->primary();
    }

    /**
     * Checkout (SF-46, PR-07, MR-05): re-checks every item under lock, then snapshots them into an order and/or a
     * reservation in ONE transaction with ONE lock pass (cart, products, variants by ascending id; 19.5). Every row is
     * re-resolved here (kind, availability, price): `order` rows and the `flexible` rows chosen as order make the order,
     * `reservation` rows and the `flexible` rows chosen as reservation make the reservation (all or nothing). A mixed
     * checkout links the two requests through `related_order_id` (on both rows). The minimum sum, the promo code,
     * delivery and payment belong to the order part only (MR-08).
     * When prices, availability or stock changed, nothing is created, the cart is brought up to date and
     * {@see CartChangedException} lists what changed (for a reservation that is short of stock the cart rows stay as
     * they are and the exception lists them in `shortages`, MR-07).
     *
     * @throws CartChangedException
     * @throws SalesException
     */
    public function checkoutFromCart(Cart $cart, CheckoutData $data): CheckoutResult
    {
        $this->viewer->assertNotPreview();
        // CA-01, CG-12: the server decides, whatever the form showed.
        $this->viewer->assertMayOrder();
        $phone = $this->contact($data->name, $data->phone, $data->consent);

        // A key that was typed must be valid whatever the cart holds; an empty one is only fine without an order part
        // (checked in the transaction, where the parts are known).
        if ($data->deliveryKey !== '' && $this->methods->delivery($data->deliveryKey) === null) {
            throw new SalesException(__('sales.errors.delivery_invalid'));
        }

        // CR-04: deferred payment is not a configured method; it is checked again under lock below.
        if ($data->paymentKey === CreditService::KEY ? $this->viewer->customer() === null || ! $this->credit->enabled()
            : $data->paymentKey !== '' && $this->methods->payment($data->paymentKey) === null) {
            throw new SalesException(__('sales.errors.payment_invalid'));
        }

        // BN-34: the compositions are read before the transaction, to know what to lock.
        $expansion = $this->expander->forCart($cart->id);

        // Retried on a deadlock (D-053): the callback only touches the DB and registers afterCommit callbacks,
        // which a rolled back attempt discards, so a repeat is safe.
        try {
            $result = $this->retryStaleBundle(function () use ($cart, $data, $phone, &$expansion): CheckoutResult|CartChangedException {
                return DB::transaction(function () use ($cart, $data, $phone, &$expansion): CheckoutResult|CartChangedException {
                    // First lock of the transaction: a second checkout of the same cart waits here and then sees it empty.
                    $lockedCart = Cart::query()->whereKey($cart->id)->lockForUpdate()->first();

                    if ($lockedCart === null) {
                        throw new SalesException(__('sales.errors.cart_empty'));
                    }

                    $items = CartItem::query()->where('cart_id', $cart->id)->orderBy('id')->get();

                    if ($items->isEmpty()) {
                        throw new SalesException(__('sales.errors.cart_empty'));
                    }

                    // CO-05, CO-08: the company is locked before the products; a change of membership stops the checkout.
                    $chosen = $this->companies->acting($this->viewer->customer())?->companyId;

                    // NF-180: a deferred order holds the owner of the account before anything of the order is locked.
                    if ($data->paymentKey === CreditService::KEY) {
                        $this->credit->lockOwner(CreditService::owner($chosen, $this->viewer->customer()?->id), newOrder: true);
                    }

                    $company = $this->actingUnderLock();

                    if (($company?->companyId) !== $chosen || ($data->shownCompany !== null && $data->shownCompany !== ($company->companyId ?? 0))) {
                        return new CartChangedException([__('b2b.companies.checkout.changed')]);
                    }

                    // BN-35, NF-142: the products of the components join the same query, ascending.
                    $products = Product::withTrashed()
                        ->whereIn('id', array_values(array_unique([...$items->pluck('product_id')->all(), ...$expansion->productIds()])))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    // Second lock level (19.5): the variants of the cart rows and the chosen ones (BN-65), by ascending id.
                    $chosenIds = $items->flatMap(fn (CartItem $item): array => array_values(BundleChoice::parse($item->bundle_choice)))->filter()->all();
                    $variantIds = array_values(array_unique([...$items->pluck('variant_id')->filter()->all(), ...$expansion->variantIds(), ...$chosenIds]));
                    $variants = $variantIds === []
                        ? collect()
                        : ProductVariant::query()->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    // With a bundle in the cart the switches are read again, now that the rows are locked.
                    if ($expansion->versions !== []) {
                        $this->bundleFeatures->syncUnderLock();
                    }

                    $bundleParts = $this->bundleParts($items->pluck('product_id')->all(), $products, $variants, $expansion);

                    // GP-13: the prices of the viewer's group for the locked rows, loaded at once and resolved inside the transaction.
                    $group = $this->viewer->group();
                    $book = $this->resolver->preload([...$products->values()->all(), ...$variants->values()->all()], $group);
                    $reasons = [];
                    $shortages = [];
                    /** @var list<array{product: Product, variant: ProductVariant|null, qty: int, price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}> $orderLines */
                    $orderLines = [];
                    /** @var list<array{product: Product, variant: ProductVariant|null, qty: int, price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}> $reservationLines */
                    $reservationLines = [];

                    foreach ($items as $item) {
                        $product = $products->get($item->product_id);
                        $variant = $item->variant_id !== null ? $variants->get($item->variant_id) : null;

                        // VR-13: the card decides the sales mode, the variant decides availability, price and stock.
                        $broken = $product === null
                            || ! $this->isSellable($product)
                            || ($item->variant_id !== null && ($variant === null || ! $variant->is_active || (int) $variant->product_id !== (int) $product->id))
                            || ($item->variant_id === null && $product->has_variants);

                        if ($broken) {
                            $reasons[] = __('sales.checkout.removed_unavailable', ['name' => $product->name ?? '']);
                            $item->delete();

                            continue;
                        }

                        // BN-65: the choice is checked against the locked rows; the line sells the chosen variants.
                        $parts = $bundleParts[$product->id] ?? null;
                        $choice = BundleChoice::parse($item->bundle_choice);

                        if ($parts !== null && ($choice !== [] || BundleChoice::open($parts) !== [])) {
                            // Switched off: the live quote says so and the row leaves like any unavailable one.
                            if (BundleChoice::open($parts) !== [] && ! $this->bundleFeatures->choiceAllowed()) {
                                $product = clone $product;
                                $this->bundleAvailability->hydrate($product, $this->bundleAvailability->evaluate($product, $parts));
                            } else {
                                $resolved = $this->bundleChoice->resolve($parts, $choice);

                                if ($resolved === null || ! $this->bundleChoice->isOpenTo($parts, $this->isSellable(...))) {
                                    $reasons[] = __('bundles.checkout.changed_named', ['name' => $product->name]);

                                    continue;
                                }

                                $parts = $resolved;
                                $product = $this->bundleChoice->card($product, $resolved);
                            }
                        }

                        /** @var Stockable&Priceable $unit */
                        $unit = $variant !== null ? $variant->setRelation('product', $product) : $product;
                        $actions = $this->availability->actionsFor($unit);
                        // MR-02: the kind is resolved again, the cart row never says what it is.
                        $kind = $actions->cartKind($this->settings->reservation_via_cart);

                        if ($kind === null) {
                            $reasons[] = __($actions->outOfStock ? 'sales.checkout.removed_out_of_stock' : 'sales.checkout.removed_unavailable', ['name' => $unit->stockName()]);
                            $item->delete();

                            continue;
                        }

                        $target = $kind->target($data->choice);
                        $qty = $item->qty;

                        // MR-02: the row moved to the other part since the checkout page was shown (the mode of the product
                        // was changed): nothing is created, the customer checks the page again.
                        [$shown, $shownVersion] = array_pad(explode(':', (string) ($data->shownTargets[$item->id] ?? ''), 2), 2, null);

                        // BN-34: the page showed another composition of the bundle.
                        if ($shownVersion !== null && $product->isBundle() && (int) $shownVersion !== $product->bundle_version) {
                            $reasons[] = __('bundles.checkout.changed_named', ['name' => $product->name]);

                            continue;
                        }

                        if ($shown !== '' && $shown !== $target->value) {
                            $reasons[] = __($target === CheckoutChoice::Reservation ? 'sales.checkout.target_now_reservation' : 'sales.checkout.target_now_order', ['name' => $unit->stockName()]);

                            continue;
                        }

                        // MR-13, D-053: the limit of one row (the cart cuts it at add; a row from the outside is cut here).
                        if ($qty > QtyLimit::MAX) {
                            $qty = QtyLimit::MAX;
                            $reasons[] = __('sales.checkout.qty_limited', ['name' => $unit->stockName(), 'qty' => $qty]);
                            $item->qty = $qty;
                            $item->save();
                        }

                        if ($target === CheckoutChoice::Reservation) {
                            // MR-07: a reservation is all or nothing; the cart row is left as it is and the customer reduces it.
                            if ($actions->maxReserveQty !== null && $qty > $actions->maxReserveQty) {
                                $reasons[] = __('sales.checkout.reserve_short', ['name' => $unit->stockName(), 'available' => $actions->maxReserveQty, 'qty' => $qty]);
                                $shortages[] = $item->id;

                                continue;
                            }
                        } elseif ($actions->maxQty !== null && $qty > $actions->maxQty) {
                            $qty = $actions->maxQty;
                            $reasons[] = __('sales.checkout.qty_reduced', ['name' => $unit->stockName(), 'qty' => $qty]);
                            $item->qty = $qty;
                            $item->save();
                        }

                        // GP-11, GP-13: the unit price for the group and the quantity that is ordered.
                        $resolved = $this->resolver->resolve($unit, $group, $qty, $book);
                        $price = $resolved->unitPrice;
                        $before = Money::fromRubles($item->price_at_add);

                        if ($price !== $before) {
                            $reasons[] = __('sales.checkout.price_changed', [
                                'name' => $unit->stockName(),
                                'old' => Money::format($before),
                                'new' => Money::format($price),
                            ]);
                            $item->price_at_add = Money::toRubles($price);
                            $item->save();
                        }

                        $line = ['product' => $product, 'variant' => $variant, 'qty' => $qty, 'price' => $price, 'resolved' => $resolved, 'choice' => $item->bundle_choice];

                        if ($parts !== null) {
                            $line['bundle'] = $this->bundleLine($parts, $group, $book);
                        }

                        if ($target === CheckoutChoice::Reservation) {
                            $reservationLines[] = $line;
                        } else {
                            $orderLines[] = $line;
                        }
                    }

                    if ($reasons !== []) {
                        // Commit the corrected cart, the exception is thrown after the transaction.
                        return new CartChangedException($reasons, $shortages);
                    }

                    // CR-04, CR-09: only the order part can be deferred; without one the method is refused.
                    if ($data->paymentKey === CreditService::KEY && $orderLines === []) {
                        throw new SalesException(__('sales.errors.payment_invalid'));
                    }

                    // MR-13: the size of one reservation.
                    if (count($reservationLines) > $this->settings->reservation_max_items) {
                        throw new SalesException(__('sales.errors.reservation_max_items', ['max' => $this->settings->reservation_max_items]));
                    }

                    $lines = [...$orderLines, ...$reservationLines];

                    // AG-11: checked on the server against the locked products, whatever the cookie says.
                    $ageLevel = $this->age->requiredForProducts(array_map(fn (array $line): Product => $line['product'], $lines));

                    if ($ageLevel !== null && ! $data->ageConfirmed) {
                        throw new SalesException(__('age_gate.errors.confirm_required', ['age' => $ageLevel->minAge()]));
                    }

                    // PV-13 г, д: ONE check for the whole checkout, before anything is created; the «order» part sets the amount.
                    $phoneVerified = $this->phoneVerified($phone, $orderLines !== [], $reservationLines !== [], false, array_sum(array_map(fn (array $line): int => $line['price'] * $line['qty'], $orderLines)));
                    $email = $this->canonicalEmail($data->email);
                    $order = null;

                    if ($orderLines !== []) {
                        $order = $this->storeCartOrder($lockedCart, $orderLines, $data, $phone, $email, $ageLevel, $phoneVerified);

                        if (! $order instanceof Order) {
                            return $order;
                        }
                    }

                    $reservation = $reservationLines === [] ? null : $this->storeReservation(
                        $reservationLines,
                        $data->name,
                        $phone,
                        $email,
                        $data->desiredDate,
                        $data->comment,
                        $data->ip,
                        $data->userAgent,
                        $ageLevel,
                        $data->promoLinkId,
                        viaCart: true,
                        channel: $data->channel,
                        phoneVerified: $phoneVerified,
                        source: $data->source,
                        reviewRequest: $this->reviewRequestAllowed($data),
                    );

                    // MR-05: the two requests of one checkout point at each other.
                    if ($order !== null && $reservation !== null) {
                        Order::query()->whereKey($order->id)->update(['related_order_id' => $reservation->id]);
                        Order::query()->whereKey($reservation->id)->update(['related_order_id' => $order->id]);
                        $order->related_order_id = $reservation->id;
                        $reservation->related_order_id = $order->id;
                        $order->syncOriginalAttribute('related_order_id');
                        $reservation->syncOriginalAttribute('related_order_id');
                    }

                    // CO-08: the limit of one order of a buyer, on the sums as created.
                    $this->assertWithinCompanyLimit($company, array_values(array_filter([$order, $reservation])));

                    // NF-152, D-345: after the numbers of both parts and the promo code — the certificate, then the points
                    // account. The points lower the total before the certificate is debited; the spend is written last.
                    // Nothing is read without either. Mail and events go after commit with these figures.
                    if ($order !== null) {
                        $this->payOrderPart($order, $lockedCart, $data);

                        // CR-04, NF-180: the credit account is the last lock of the checkout.
                        if ($data->paymentKey === CreditService::KEY && ($buyer = $this->viewer->customer()) !== null) {
                            $this->credit->applyAtCheckout($order, $buyer);
                        }
                    }

                    CartItem::query()->where('cart_id', $cart->id)->delete();

                    return new CheckoutResult($order, $reservation);
                }, self::DEADLOCK_ATTEMPTS);
            }, function () use ($cart, &$expansion): void {
                $expansion = $this->expander->forCart($cart->id);
            });
        } catch (InsufficientStockException $e) {
            // The transaction (both parts) was rolled back; the pre-checks make this a race with a change of stock.
            $shortage = CartItem::query()
                ->where('cart_id', $cart->id)
                ->where('product_id', $e->product->id)
                ->where('variant_key', $e->stockable->stockVariantId() ?? 0)
                ->value('id');
            [$message, $bundleRow] = $this->bundleShortage($cart->id, $e, $expansion);
            $shortage ??= $bundleRow;

            throw new CartChangedException([$message], $shortage !== null ? [(int) $shortage] : []);
        }

        if ($result instanceof CartChangedException) {
            throw $result;
        }

        return $result;
    }

    /**
     * GC-14, LP-15: what pays and discounts the «order» part of a checkout, in the order of D-345: certificate lock →
     * account lock and `settle()` → points → total → `redeem` → `spend`.
     *
     * @throws CartChangedException
     */
    private function payOrderPart(Order $order, Cart $cart, CheckoutData $data): void
    {
        $points = null;
        $certificate = null;

        if ((int) $cart->points_to_spend > 0 || (int) $data->shownPoints > 0) {
            if ($cart->gift_certificate_id !== null) {
                $certificate = $this->certificates->lock($cart->gift_certificate_id);
            }

            $points = $this->loyalty->checkout($order, $cart, $this->viewer->customer(), $this->viewer->group(), $data->shownPoints);
        }

        if ($cart->gift_certificate_id !== null || (int) $data->shownCertificate > 0) {
            $this->certificates->checkout($order, $cart, $data->shownCertificate, $certificate);
        }

        if ($points !== null) {
            $this->loyalty->complete($order, $points);
            $cart->forceFill(['points_to_spend' => null])->save();
        }
    }

    /**
     * The order part of a checkout (SF-46, SF-43, SF-45, PM-11): minimum sum, promo code, delivery and payment, then the
     * stock deduction. Runs inside the checkout transaction after the products and variants are locked.
     *
     * @param  list<array{product: Product, variant: ProductVariant|null, qty: int, price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}>  $lines
     * @return Order|CartChangedException the exception when the promo code no longer applies (nothing was counted)
     *
     * @throws SalesException
     */
    private function storeCartOrder(Cart $lockedCart, array $lines, CheckoutData $data, string $phone, ?string $email, ?AgeRestriction $ageLevel, bool $phoneVerified): Order|CartChangedException
    {
        $delivery = $this->methods->delivery($data->deliveryKey)
            ?? throw new SalesException(__('sales.errors.delivery_invalid'));
        $payment = ($data->paymentKey === CreditService::KEY ? $this->creditOption() : $this->methods->payment($data->paymentKey))
            ?? throw new SalesException(__('sales.errors.payment_invalid'));
        $address = $this->blankToNull($data->address);

        if ($delivery->requiresAddress && $address === null) {
            throw new SalesException(__('sales.errors.address_required'));
        }

        $itemsTotal = array_sum(array_map(fn (array $line): int => $line['price'] * $line['qty'], $lines));
        // CG-08: the group's minimum replaces the shop-wide one; checked on the server, against current prices.
        $min = $this->viewer->access()->minOrderAmount ?? $this->settings->min_order_amount;

        if ($min > 0 && $itemsTotal < $min) {
            throw new SalesException(__('sales.errors.min_order', [
                'min' => Money::format($min),
                'missing' => Money::format($min - $itemsTotal),
            ]));
        }

        $promoViewer = PromoViewer::fromContext($this->viewer, $email, $phone);
        $promoLines = array_map(
            fn (array $line): PromoLine => PromoLine::make(self::promoKey($line['product'], $line['variant'], $line['choice'] ?? ''), $line['product'], $line['variant']?->id, $line['qty'], $line['price'], $this->oldPriceOf($line)),
            $lines,
        );
        $code = $lockedCart->promo_code !== null && $lockedCart->promo_code !== '' ? $lockedCart->promo_code : null;

        // DS-15, DS-12: the automatic discounts are calculated again from the locked rows and the current rules, then
        // the code variant is chosen without counting anything.
        $rules = $this->autoDiscounts->rules();
        $discountLines = [];

        if ($rules !== []) {
            foreach ($lines as $i => $line) {
                $cost = $line['variant']->cost_price ?? $line['product']->cost_price;
                $cost = isset($line['bundle']) ? $line['bundle']->cost : ($cost === null ? null : Money::fromRubles((string) $cost));
                $discountLines[] = DiscountLine::fromPromoLine($promoLines[$i], $cost);
            }
        }

        $outcome = $this->combiner->choose($promoLines, $discountLines, $rules, $this->autoDiscounts->context($promoViewer->groupId, $data->channel), $rules === [] ? null : $code, $promoViewer);
        $discounts = $outcome->discounts;
        $autoDiscount = $discounts->total();

        // PM-11: the promo code is locked after the products and variants, validated again and counted atomically. A
        // code that lost to the automatic discounts stays in the cart and is not counted (DS-12).
        $promo = null;

        // A guest whose used-up code had already lost on the page (the page does not know the contacts yet) gets the
        // order the page showed: without the code and without a refusal.
        $lostOnPage = $code !== null && $promoViewer->customerId === null && $outcome->promo?->failure === PromoFailure::PerCustomerLimit
            && $this->combiner->choose($promoLines, $discountLines, $rules, $this->autoDiscounts->context($promoViewer->groupId, $data->channel), $code, $promoViewer->withContact(null, null))->promo?->failure === PromoFailure::AutoDiscountBetter;

        if ($code !== null && ! $lostOnPage && $outcome->promo?->failure !== PromoFailure::AutoDiscountBetter) {
            $promo = $this->promos->claim($code, $outcome->lines, $promoViewer);
            // DS-12: the claim read the code under lock; it is compared with the evaluation without the lock (null while
            // there are no rules). Every refusal below that keeps the code in the cart needs the two to differ, so that
            // the next attempt, which evaluates the code as it is now, gets through or removes the code.
            $all = $outcome->all->total();
            $evaluated = $outcome->promo;

            if (! $promo->isApplied()) {
                // Only when the code applied a moment ago: a code that never takes anything off leaves the cart below.
                if ($all > 0 && $evaluated?->isApplied() && $promo->failure === PromoFailure::NoDiscount) {
                    return new CartChangedException([__('discounts.cart.changed')]);
                }

                // Back to the cart with the reason; the code leaves the cart, nothing was counted. The flag stops the
                // `shop_promo` cookie code from being re-applied (and refused again) — the customer must retype it.
                $lockedCart->promo_code = null;
                $lockedCart->promo_applied_manually = true;
                $lockedCart->save();

                return new CartChangedException([(string) $promo->message]);
            }

            // Thrown inside the transaction: the use that was just counted is rolled back. The variant was chosen for
            // another kind of code, or the automatic discounts alone are no worse now.
            if (($evaluated !== null && $promo->freeDelivery !== $evaluated->freeDelivery)
                || ($all > 0 && ! $promo->freeDelivery && (! $evaluated?->isApplied() || $autoDiscount + $promo->discount <= $all))) {
                throw new CartChangedException([__('discounts.cart.changed')]);
            }
        }

        $promoDiscount = $promo === null ? 0 : $promo->discount;

        // DS-15: the buyer never gets less than the page showed. Thrown inside the transaction, so that a use of the code
        // that was just counted is rolled back with everything else.
        if ($data->shownDiscount !== null && $autoDiscount + $promoDiscount < $data->shownDiscount) {
            throw new CartChangedException([__('discounts.cart.changed')]);
        }
        // PM-02: the free-delivery code zeroes the price over the «free from» rule of the method (SF-45). A zones method
        // is priced again here from the locked rows; the form sends no price (DZ-08).
        [$quote, $destination, $parcel] = $this->quoteDelivery($delivery, $data, $lines, $itemsTotal, (int) $lockedCart->id);
        $point = null;

        // PP-09: only an identifier comes from the form; the point is checked against the method, city and parcel.
        if ($delivery->carrier?->service === CarrierService::Pickup && $destination !== null) {
            $point = $this->pickupPoints->find($data->pickupPointId, $delivery->carrier->carrier, $destination);

            if ($point === null || $this->pickupPoints->unfit($point, $parcel) !== null) {
                throw new SalesException(__('delivery.errors.pickup_unavailable'));
            }

            $address = $this->pickupPoints->addressLine($point);
        }

        // Before anything makes it free: without an answer of the service there is no order.
        if ($quote->isPending()) {
            throw new DeliveryPriceChangedException(__('delivery.errors.price_unquoted'));
        }

        if ($promo?->freeDelivery) {
            $quote = $quote->free();
        }

        $deliveryPrice = $quote->price;

        // DZ-08: a price that depends on the address must have been on the screen; «none was shown» (the address or the
        // method arrived together with the submit) counts as changed, and so does another term at the same price. Thrown
        // inside the transaction, so a counted use of the promo code is rolled back.
        if ($delivery->kind !== DeliveryKind::Fixed && $data->shownDeliveryPrice !== $deliveryPrice) {
            $key = $quote->isManager() ? 'delivery.errors.price_manager' : ($data->shownDeliveryPrice === null ? 'delivery.errors.price_unseen' : 'delivery.errors.price_changed');

            throw new DeliveryPriceChangedException(__($key, ['price' => $this->quotes->label($quote)]));
        }

        if ($delivery->kind !== DeliveryKind::Fixed && $data->shownDeliveryTerm !== null && $data->shownDeliveryTerm !== (string) $quote->term()) {
            throw new DeliveryPriceChangedException(__('delivery.errors.term_changed', ['term' => $quote->term() ?? '—']));
        }

        $order = $this->createRecord(OrderType::Order, [
            'customer_name' => trim($data->name),
            'customer_phone' => $phone,
            'customer_email' => $email,
            'delivery_method' => $delivery->name,
            'delivery_address' => $address,
            'delivery_price' => Money::toRubles($deliveryPrice),
            'payment_method' => $payment->name,
            'items_total' => Money::toRubles($itemsTotal),
            // PM-18, DS-18: items_total - auto_discount - promo_discount - manual_discount (0 at creation) + delivery_price.
            'total' => Money::toRubles($itemsTotal - $autoDiscount - $promoDiscount + $deliveryPrice),
            'customer_comment' => $this->blankToNull($data->comment),
            'age_confirmed_level' => $ageLevel,
            'channel' => $data->channel,
            'phone_verified' => $phoneVerified,
        ], $data->ip, $data->userAgent, $lines, [
            'promo_code_id' => $promo?->code?->id,
            'promo_code' => $promo?->code?->code,
            'promo_discount' => Money::toRubles($promoDiscount),
            'promo_link_id' => $this->promos->validLinkId($data->promoLinkId),
            'auto_discount' => Money::toRubles($autoDiscount),
            'review_request_allowed' => $this->reviewRequestAllowed($data),
        ], $promo, $data->source, $discounts);

        if ($promo !== null) {
            $this->promos->record($order, $promo, $promoViewer);
        }

        // DL-12: delivery data of a zones method, in the same transaction.
        if ($destination !== null && $quote->source !== null) {
            $this->deliveries->record($order, $delivery, $destination, $quote, $parcel, $quote->source, $quote->confirmed(), $point);
        }

        // PP-11: offered first at the next order to the same city.
        if ($point !== null) {
            $this->viewer->customer()?->forceFill(['last_pickup_point_id' => $point->id])->saveQuietly();
        }

        $this->stock->deductForOrder($order, StockContext::customer());

        return $this->finishCreate($order);
    }

    /** CR-04: the method of the buyer's terms, named on the order; the limit is checked at the end. */
    private function creditOption(): ?PaymentOption
    {
        $buyer = $this->viewer->customer();
        $account = $buyer === null || ! $this->credit->enabled() ? null : $this->credit->accountFor($buyer);

        return $account === null ? null : CreditService::option($account);
    }

    /**
     * The price of the chosen method for these rows, with the address and the parcel of a zones method.
     *
     * @param  list<array{product: Product, variant: ProductVariant|null, qty: int, price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}>  $lines
     * @return array{DeliveryPrice, Destination|null, Parcel|null}
     *
     * @throws SalesException
     */
    private function quoteDelivery(DeliveryOption $delivery, CheckoutData $data, array $lines, int $itemsTotal, int $cartId): array
    {
        if ($delivery->kind === DeliveryKind::Fixed) {
            return [$this->deliveryPricing->price($delivery, null, null, $itemsTotal), null, null];
        }

        $destination = $data->destination ?? throw new SalesException(__('delivery.errors.destination_required'));
        $parcel = $this->deliveryFeatures->dimensions()
            ? $this->parcels->estimate(array_map(fn (array $line): array => ['product' => $line['product'], 'variant' => $line['variant'], 'qty' => $line['qty']], $lines))
            : null;
        // DL-11: placing the order never asks a service: the offer the page showed, else a fresh cached answer. With
        // neither, the order is not created at a fallback price: the page quotes again and asks to confirm.
        $quote = $this->deliveryPricing->price($delivery, $destination, $parcel, $itemsTotal, $cartId, QuoteMode::Submit);

        if ($quote->unavailable !== null) {
            throw new SalesException($quote->unavailable->message());
        }

        return [$quote, $destination, $parcel];
    }

    /**
     * The reservation record, its stock hold and its events: shared by the one-product form (SF-50) and the cart (MR-05,
     * MR-07). One `reserved_until` for every row (now + the configured hours, MR-06), one optional desired date; the hold
     * of all rows is all or nothing ({@see StockService::holdForReservation()} throws {@see InsufficientStockException}).
     * Runs inside a transaction with the products and variants of the rows locked.
     *
     * @param  list<array{product: Product, variant: ProductVariant|null, qty: int, price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}>  $lines
     *
     * @throws SalesException
     */
    private function storeReservation(array $lines, string $name, string $phone, ?string $email, ?CarbonInterface $desiredDate, ?string $comment, string $ip, ?string $userAgent, ?AgeRestriction $ageLevel, ?int $promoLinkId, bool $viaCart, OrderChannel $channel = OrderChannel::Web, bool $phoneVerified = false, ?TrafficSource $source = null, bool $reviewRequest = false): Order
    {
        $reservedUntil = now()->addHours($this->settings->reservation_hours);

        if ($desiredDate !== null) {
            $desired = $desiredDate->copy()->startOfDay();

            if ($desired->lt(now()->startOfDay()) || $desired->gt($reservedUntil->copy()->startOfDay())) {
                throw new SalesException(__('sales.errors.desired_date'));
            }
        }

        $total = array_sum(array_map(fn (array $line): int => $line['price'] * $line['qty'], $lines));

        $order = $this->createRecord(OrderType::Reservation, [
            'customer_name' => trim($name),
            'customer_phone' => $phone,
            'customer_email' => $email,
            'delivery_price' => '0.00',
            'items_total' => Money::toRubles($total),
            'total' => Money::toRubles($total),
            'customer_comment' => $this->blankToNull($comment),
            'reserved_until' => $reservedUntil,
            'desired_date' => $desiredDate?->copy()->startOfDay(),
            'age_confirmed_level' => $ageLevel,
            'channel' => $channel,
            'phone_verified' => $phoneVerified,
        ], $ip, $userAgent, $lines, [
            // PM-07, PM-24: no promo code, but the order is attributed to the promo link.
            'promo_link_id' => $this->promos->validLinkId($promoLinkId),
            'reserved_via_cart' => $viaCart,
            'review_request_allowed' => $reviewRequest,
        ], source: $source);

        $this->stock->holdForReservation($order, StockContext::customer());

        return $this->finishCreate($order);
    }

    /**
     * Reservation of one product, or of one of its variants (SF-50, SF-51, VR-14). `$choice`: BN-65, the variants of the
     * choosable rows of a bundle by card id.
     *
     * @param  array<int, int>  $choice
     *
     * @throws SalesException
     */
    public function createReservation(Product $product, ReservationData $data, ?int $variantId = null, array $choice = []): Order
    {
        $this->viewer->assertNotPreview();
        // CA-01, CG-12: the server decides, whatever the form showed.
        $this->viewer->assertMayOrder();
        $phone = $this->contact($data->name, $data->phone, $data->consent);

        if ($data->qty < 1 || $data->qty > QtyLimit::MAX) {
            throw new SalesException(__('sales.errors.qty_invalid'));
        }

        $expansion = $this->expander->forProduct($product);

        $attempt = function () use ($product, $data, $phone, $variantId, $choice, &$expansion): Order {
            return DB::transaction(function () use ($product, $data, $phone, $variantId, $choice, &$expansion): Order {
                $company = $this->actingAsPriced();
                [$locked, $variant, $bundleLine] = $this->lockForReservation($product, $variantId, $expansion, $choice);
                $unit = $variant ?? $locked;
                $actions = $this->availability->actionsFor($unit);

                if (! $actions->canReserve) {
                    throw new SalesException(__('sales.errors.reservation_unavailable'));
                }

                if ($actions->maxReserveQty !== null && $data->qty > $actions->maxReserveQty) {
                    throw new SalesException(__('sales.errors.reservation_qty', ['max' => $actions->maxReserveQty]));
                }

                // AG-11: the same server-side check for a reservation.
                $ageLevel = $this->age->requiredForProducts([$locked]);

                if ($ageLevel !== null && ! $data->ageConfirmed) {
                    throw new SalesException(__('age_gate.errors.confirm_required', ['age' => $ageLevel->minAge()]));
                }

                // GP-12: a reservation is priced for the viewer's group and the reserved quantity, too.
                $resolved = $this->resolver->resolve($unit, $this->viewer->group(), $data->qty);
                // PV-13 г: the phone is checked in the transaction, before the reservation is created.
                $phoneVerified = $this->phoneVerified($phone, false, true, false, 0);

                $line = ['product' => $locked, 'variant' => $variant, 'qty' => $data->qty, 'price' => $resolved->unitPrice, 'resolved' => $resolved, 'choice' => BundleChoice::canonical($choice)];

                if ($bundleLine !== null) {
                    $line['bundle'] = $this->bundleLine($bundleLine['parts'], $this->viewer->group(), $bundleLine['book']);
                }

                $reservation = $this->storeReservation(
                    [$line],
                    $data->name,
                    $phone,
                    $this->canonicalEmail($data->email),
                    $data->desiredDate,
                    $data->comment,
                    $data->ip,
                    $data->userAgent,
                    $ageLevel,
                    $data->promoLinkId,
                    viaCart: false,
                    channel: $data->channel,
                    phoneVerified: $phoneVerified,
                    source: $data->source,
                );
                $this->assertWithinCompanyLimit($company, [$reservation]);

                return $reservation;
            }, self::DEADLOCK_ATTEMPTS);
        };

        try {
            return $this->retryStaleBundle($attempt, function () use ($product, &$expansion): void {
                $expansion = $this->expander->forProduct($product);
            });
        } catch (InsufficientStockException $e) {
            throw $product->isBundle()
                ? new SalesException(__('bundles.checkout.short', ['bundle' => $product->name, 'name' => $e->stockable->stockName(), 'available' => $e->available]))
                : $e;
        }
    }

    /**
     * Inquiry about a product or one of its variants (SF-60, VR-14): the price is the current one or empty for
     * «Цена по запросу»; no stock change. BN-65: a bundle with choosable rows keeps the choice and its caption.
     *
     * @param  array<int, int>  $choice
     *
     * @throws SalesException
     */
    public function createInquiry(Product $product, InquiryData $data, ?int $variantId = null, array $choice = []): Order
    {
        $this->viewer->assertNotPreview();
        // CA-01, CG-12: the server decides, whatever the form showed.
        $this->viewer->assertMayOrder();
        $phone = $this->contact($data->name, $data->phone, $data->consent);

        if ($data->qty < 1 || $data->qty > QtyLimit::MAX) {
            throw new SalesException(__('sales.errors.qty_invalid'));
        }

        return DB::transaction(function () use ($product, $data, $phone, $variantId, $choice): Order {
            // CO-05: the company first, as everywhere; a changed choice stops the request.
            $this->actingAsPriced();
            [$locked, $variant] = $this->lockSellable($product, $variantId);

            if ($choice !== []) {
                $this->bundleFeatures->syncUnderLock();
            }

            // BN-15: a request about a bundle takes no snapshot and no stock.
            $quote = $this->bundleAvailability->hydrateAll([$locked])[$locked->id] ?? null;
            $choiceLabel = null;
            $parts = $quote === null ? [] : $quote->parts;

            if ($choice !== [] || BundleChoice::open($parts) !== []) {
                // BN-56: no request about a choice that is switched off, whatever the cache says.
                if ($this->bundleChoice->resolve($parts, $choice) === null) {
                    throw new SalesException($this->bundleChoice->refusal($parts, $choice));
                }

                if (! $this->bundleChoice->isOpenTo($parts, $this->isSellable(...))) {
                    throw new SalesException(__('bundles.cart.unavailable'));
                }

                $choiceLabel = mb_substr($this->bundleChoice->label($parts, $choice), 0, 255);
            }

            if (! $this->availability->actionsFor($variant ?? $locked)->canInquire) {
                throw new SalesException(__('sales.errors.inquiry_unavailable'));
            }

            // CG-06: a group that sees no prices gets an inquiry without a price.
            $resolved = $locked->price_on_request || ! $this->viewer->access()->showsPrices() ? null : $this->resolver->resolve($variant ?? $locked, $this->viewer->group(), $data->qty);
            $price = $resolved?->unitPrice;
            $total = $price === null ? null : Money::toRubles($price * $data->qty);

            $phoneVerified = $this->phoneVerified($phone, false, false, true, 0);

            $order = $this->createRecord(OrderType::Inquiry, [
                'customer_name' => trim($data->name),
                'customer_phone' => $phone,
                'customer_email' => $this->canonicalEmail($data->email),
                'delivery_price' => '0.00',
                'items_total' => $total,
                'total' => $total,
                'customer_comment' => $this->blankToNull($data->comment),
                'channel' => $data->channel,
                'phone_verified' => $phoneVerified,
            ], $data->ip, $data->userAgent, [['product' => $locked, 'variant' => $variant, 'qty' => $data->qty, 'price' => $price, 'resolved' => $resolved,
                ...($choiceLabel === null ? [] : ['choice' => BundleChoice::canonical($choice), 'choiceLabel' => $choiceLabel])]], [
                    'promo_link_id' => $this->promos->validLinkId($data->promoLinkId),
                ], source: $data->source);

            return $this->finishCreate($order);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Manual status change (OR-04) with the stock effects of Appendix B. For a reservation moving
     * `new` -> `reserved` a new term can be given. For an order moving to «Отправлен» while tracking is on the delivery
     * service and the number can be given (TR-05); «Требовать трек-номер» refuses the move without them.
     *
     * @throws InvalidOrderTransitionException
     * @throws SalesException
     */
    public function changeStatus(Order $order, OrderStatus $to, ?User $user = null, ?string $comment = null, ?CarbonInterface $newReservedUntil = null, ?StatusChangeSource $source = null, bool $quiet = false, ?TrackingData $tracking = null): Order
    {
        $this->transition($order, $to, $user, $comment, $newReservedUntil, bySystem: false, onlyIfOverdue: false, source: $source, quiet: $quiet, tracking: $tracking);

        return $order;
    }

    /**
     * The «Трек-номер» action of the order card (TR-05): enter in advance, correct or erase the number of an order in
     * `confirmed`, `ready` or `shipped`; `completed` is read-only. Lock, version check, version + 1 and a change log row
     * per changed value. For a shipped order the customer is told after commit when `$notify` (TR-06).
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function setTracking(int $orderId, int $expectedVersion, TrackingData $data, User $actor, bool $notify = false): Order
    {
        if (! app(PermissionService::class)->allows($actor, 'orders.update') || ! $this->desk->tracking_enabled) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($orderId, $expectedVersion, $data, $actor, $notify): Order {
            $fresh = Order::query()->whereKey($orderId)->lockForUpdate()->first()
                ?? throw new SalesException(__('order_edit.errors.not_found'));

            if ((int) $fresh->version !== $expectedVersion) {
                $name = $fresh->updated_by_user_id === null ? null : User::query()->whereKey($fresh->updated_by_user_id)->value('name');

                throw new ConcurrentEditException($name, $fresh->updated_at);
            }

            if (! self::allowsTracking($fresh)) {
                throw new SalesException(__('order_desk.tracking.errors.status'));
            }

            // TR-05: with «Требовать трек-номер» a shipped order keeps a number; it may still be changed.
            if ($this->desk->tracking_required && $fresh->status === OrderStatus::Shipped && filled($fresh->tracking_number) && $data->isEmpty()) {
                throw new SalesException(__('order_desk.tracking.errors.erase_required'));
            }

            $numberBefore = $fresh->tracking_number;

            if (! $this->applyTracking($fresh, $data, $actor)) {
                return $fresh;
            }

            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = $actor->id;
            $fresh->save();

            $announce = $notify && $fresh->status === OrderStatus::Shipped
                && $fresh->tracking_number !== null && $fresh->tracking_number !== $numberBefore;

            DB::afterCommit(function () use ($fresh, $announce): void {
                try {
                    OrderChangedForReports::dispatch($fresh);

                    if ($announce) {
                        app(TrackingNotifier::class)->announce($fresh);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return $fresh;
        });
    }

    /**
     * SH-06, SH-09: the number of a shipment goes to the order (or is erased) the way a typed one does: lock, change log,
     * version + 1. Not the rules of the manual form: the service of a shipment may not be in the list of TR-02.
     *
     * @param  string|null  $number  null erases, only while the order still has `$erasing`
     * @return bool whether the order changed
     */
    public function setShipmentTracking(int $orderId, CarrierCode $carrier, ?string $number, ?User $actor, bool $notify = false, ?string $erasing = null): bool
    {
        return DB::transaction(function () use ($orderId, $carrier, $number, $actor, $notify, $erasing): bool {
            $fresh = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($fresh === null || ! $this->desk->tracking_enabled
                || ($number !== null && ! self::allowsTracking($fresh))
                || ($number === null && ($erasing === null || $fresh->tracking_number !== $erasing))) {
                return false;
            }

            $before = $fresh->tracking_number;
            $columns = $number === null
                ? ['shipping_carrier' => null, 'shipping_carrier_name' => null, 'tracking_number' => null, 'tracking_url' => null]
                : ['shipping_carrier' => $carrier->value, 'shipping_carrier_name' => $this->carriers->find($carrier->value)['name'] ?? $carrier->label(), 'tracking_number' => mb_substr($number, 0, 64), 'tracking_url' => null];

            if (! $this->writeTracking($fresh, $columns, $actor)) {
                return false;
            }

            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = $actor?->id;
            $fresh->save();

            $announce = $notify && $fresh->tracking_number !== null && $fresh->tracking_number !== $before;

            DB::afterCommit(function () use ($fresh, $announce): void {
                try {
                    OrderChangedForReports::dispatch($fresh);

                    if ($announce) {
                        app(TrackingNotifier::class)->announce($fresh);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return true;
        });
    }

    /**
     * TK-07: a status moved by the tracking of a delivery service: one allowed step forward, only when the order was not
     * touched since it was read. The same transition a staff member makes, with its notices; no user is put in.
     *
     * @return bool false when the order changed meanwhile or the step is not allowed
     */
    public function advanceByDelivery(Order $order, OrderStatus $to, string $comment): bool
    {
        if (! in_array($to, [OrderStatus::Shipped, OrderStatus::Completed], true)
            || ! $this->transitions->canTransition($order->type, $order->status, $to)) {
            return false;
        }

        try {
            return $this->transition($order, $to, null, $comment, null, bySystem: false, onlyIfOverdue: false, source: StatusChangeSource::Delivery, expected: [(int) $order->version, $order->status]);
        } catch (SalesException|InvalidOrderTransitionException) {
            return false;
        }
    }

    /**
     * RP-12: a staff member changes who is responsible; an empty value leaves the request without one (the next staff
     * action assigns it again). The change goes to the change log and the audit journal.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function setManager(int $orderId, int $expectedVersion, ?int $managerId, User $actor): Order
    {
        if (! app(PermissionService::class)->allows($actor, 'orders.update')) {
            throw new AuthorizationException;
        }

        if (! $this->desk->manager_field_enabled) {
            throw new SalesException(__('order_desk.manager.disabled'));
        }

        return DB::transaction(function () use ($orderId, $expectedVersion, $managerId, $actor): Order {
            $fresh = Order::query()->whereKey($orderId)->lockForUpdate()->first()
                ?? throw new SalesException(__('order_edit.errors.not_found'));

            if ((int) $fresh->version !== $expectedVersion) {
                $name = $fresh->updated_by_user_id === null ? null : User::query()->whereKey($fresh->updated_by_user_id)->value('name');

                throw new ConcurrentEditException($name, $fresh->updated_at);
            }

            $old = $fresh->manager_id === null ? null : (int) $fresh->manager_id;

            if ($old === $managerId) {
                return $fresh;
            }

            $new = $managerId === null ? null : User::query()->whereKey($managerId)->where('is_active', true)->first()
                ?? throw new SalesException(__('order_desk.manager.unavailable'));

            $fresh->manager_id = $new?->id;
            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = $actor->id;
            $fresh->save();

            OrderChange::query()->create([
                'order_id' => $fresh->id,
                'batch_uuid' => (string) Str::uuid(),
                'kind' => OrderChangeKind::Field,
                'field' => 'manager',
                'order_item_id' => null,
                'item_label' => null,
                'old_value' => $old === null ? null : User::query()->whereKey($old)->value('name'),
                'new_value' => $new?->name,
                'user_id' => $actor->id,
                'created_at' => now(),
            ]);

            app(AuditLogger::class)->record(AuditAction::OrderManagerChanged, $actor, $fresh, [
                'number' => $fresh->number,
                'manager_id' => $new?->id,
            ]);

            DB::afterCommit(fn () => OrderChangedForReports::dispatch($fresh));

            return $fresh;
        });
    }

    /**
     * AR-04: the responsible staff member set by an automation rule (no actor). A set value stays unless `$replace`.
     *
     * @return 'assigned'|'already_set'|'gone'
     */
    public function assignManagerByRule(int $orderId, User $manager, bool $replace): string
    {
        return DB::transaction(function () use ($orderId, $manager, $replace): string {
            $fresh = Order::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($fresh === null) {
                return 'gone';
            }

            if ($fresh->manager_id !== null && (! $replace || $fresh->manager_id === $manager->id)) {
                return 'already_set';
            }

            $fresh->manager_id = $manager->id;
            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = null;
            $fresh->save();

            app(AuditLogger::class)->record(AuditAction::OrderManagerChanged, null, $fresh, [
                'number' => $fresh->number,
                'manager_id' => $manager->id,
            ], StatusChangeSource::Automation);

            DB::afterCommit(fn () => OrderChangedForReports::dispatch($fresh));

            return 'assigned';
        }, self::DEADLOCK_ATTEMPTS);
    }

    /** TR-05: an order whose number may still be entered or changed. */
    public static function allowsTracking(Order $order): bool
    {
        return $order->type === OrderType::Order
            && in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Ready, OrderStatus::Shipped], true);
    }

    /**
     * Writes the tracking columns to the locked model (not saved) and one change log row per changed value (OE-07).
     *
     * @return bool whether anything changed
     */
    private function applyTracking(Order $order, TrackingData $data, ?User $user): bool
    {
        return $this->writeTracking($order, $this->carriers->columns($data, $order), $user);
    }

    /**
     * @param  array{shipping_carrier: string|null, shipping_carrier_name: string|null, tracking_number: string|null, tracking_url: string|null}  $columns
     */
    private function writeTracking(Order $order, array $columns, ?User $user): bool
    {
        $batch = (string) Str::uuid();
        $changed = false;

        foreach (['shipping_carrier_name' => 'shipping_carrier', 'tracking_number' => 'tracking_number', 'tracking_url' => 'tracking_url'] as $column => $field) {
            $old = $order->{$column};
            $new = $columns[$column];

            if ($old === $new) {
                continue;
            }

            $changed = true;
            OrderChange::query()->create([
                'order_id' => $order->id,
                'batch_uuid' => $batch,
                'kind' => OrderChangeKind::Delivery,
                'field' => $field,
                'order_item_id' => null,
                'item_label' => null,
                'old_value' => $old,
                'new_value' => $new,
                'user_id' => $user?->id,
                'created_at' => now(),
            ]);
        }

        $changed = $changed || $order->shipping_carrier !== $columns['shipping_carrier'];
        $order->forceFill($columns);

        return $changed;
    }

    /**
     * OE-12: «Создать заказ из заявки» - a new order from an inquiry, the inquiry is closed. The work is done by
     * {@see OrderEditor}, so that the stock, the prices and the checks are those of an edit.
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function createFromInquiry(Order $inquiry, int $expectedVersion, EditData $data, User $actor): Order
    {
        return app(OrderEditor::class)->createFromInquiry($inquiry, $expectedVersion, $data, $actor);
    }

    /**
     * Extend an active reservation by N hours counted from the later of now and the current term (OR-05).
     *
     * @throws SalesException
     */
    public function extendReservation(Order $order, int $hours, ?User $user = null, ?StatusChangeSource $source = null): Order
    {
        if ($hours < 1) {
            throw new SalesException(__('sales.errors.extend_hours'));
        }

        DB::transaction(function () use ($order, $hours, $user, $source): void {
            /** @var Order $fresh */
            $fresh = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->type !== OrderType::Reservation || ! in_array($fresh->status, [OrderStatus::New, OrderStatus::Reserved], true)) {
                throw new SalesException(__('sales.errors.extend_only_reservation'));
            }

            $base = $fresh->reserved_until !== null && $fresh->reserved_until->gt(now()) ? $fresh->reserved_until : now();
            $fresh->reserved_until = $base->copy()->addHours($hours);
            // A new term deserves a new "expires soon" notification (stage 6).
            $fresh->expiring_notified_at = null;
            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = $user?->id;
            $assigned = $this->assignManager($fresh, $user);
            $fresh->save();

            if ($assigned) {
                DB::afterCommit(fn () => OrderChangedForReports::dispatch($fresh));
            }

            $this->history($fresh, $fresh->status, $fresh->status, $user, __('sales.history.extended', ['hours' => $hours]), $source);
        });

        return $order->refresh();
    }

    /**
     * Admin deletion (OR-07, D-051): an active request that still holds stock gives it back (reservation: release,
     * order: return), a history row is written, then the request is soft deleted - all in one transaction.
     * Requests in a final status keep their stock effect. Deleting an already deleted request does nothing.
     */
    public function delete(Order $order, ?User $user = null, ?StatusChangeSource $source = null): void
    {
        // RB-11: a staff member needs `orders.delete`; no user means a system action (console, cleanup).
        if ($user !== null && ! app(PermissionService::class)->allows($user, 'orders.delete')) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($order, $user, $source): void {
            /** @var Order|null $fresh */
            $fresh = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if ($fresh === null) {
                return;
            }

            // RT-21: a posted return refuses the deletion, drafts go with the request.
            app(ReturnService::class)->removeForDeletedOrder($fresh, $user);

            $this->stock->settleForDeletion($fresh, StockContext::by($user, $source));

            // A deleted active request gives its promo code back, like its stock (PM-12), and then its certificate (GC-21).
            if (! $fresh->status->isFinal()) {
                $this->promos->release($fresh);

                if ($this->certificates->restoreAll($fresh, __('certificates.comments.delete', ['number' => $fresh->number]), $user?->id)) {
                    $this->payments->sync($fresh);
                }

                // LP-18: and then the points (the account is locked last).
                if ($this->loyalty->restoreAll($fresh, $user?->id)) {
                    $fresh->saveQuietly();
                }
            }

            $this->history($fresh, $fresh->status, $fresh->status, $user, __('sales.history.deleted'), $source);
            $fresh->delete();
        }, self::DEADLOCK_ATTEMPTS);

        $order->refresh();
    }

    /**
     * Expire reservations whose term has passed (SF-53): status `expired`, reserved stock returned. Every
     * reservation is handled in its own transaction and re-checked under lock, so repeated runs are harmless.
     * Reservations are taken in batches; when `$deadline` (microtime) passes, the rest waits for the next run.
     * Returns the number of expired reservations.
     */
    public function expireReservations(?float $deadline = null): int
    {
        $expired = 0;
        $lastId = 0;
        $batch = 100;

        do {
            $ids = Order::query()->overdueReservations()->where('orders.id', '>', $lastId)->orderBy('orders.id')->limit($batch)->pluck('id');

            foreach ($ids as $id) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return $expired;
                }

                $lastId = (int) $id;

                try {
                    $order = Order::query()->find($id);

                    if ($order !== null && $this->transition($order, OrderStatus::Expired, null, __('sales.history.expired'), null, bySystem: true, onlyIfOverdue: true)) {
                        $expired++;
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } while ($ids->count() === $batch);

        return $expired;
    }

    /**
     * @return bool whether the status was changed
     */
    /**
     * @param  array{0: int, 1: OrderStatus}|null  $expected  version and status the caller read
     */
    private function transition(Order $order, OrderStatus $to, ?User $user, ?string $comment, ?CarbonInterface $newReservedUntil, bool $bySystem, bool $onlyIfOverdue, ?StatusChangeSource $source = null, bool $quiet = false, ?TrackingData $tracking = null, ?array $expected = null): bool
    {
        $changed = DB::transaction(function () use ($order, $to, $user, $comment, $newReservedUntil, $bySystem, $onlyIfOverdue, $source, $quiet, $tracking, $expected): bool {
            /** @var Order $fresh */
            $fresh = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $from = $fresh->status;

            if ($expected !== null && ((int) $fresh->version !== $expected[0] || $from !== $expected[1])) {
                return false;
            }

            if ($onlyIfOverdue && ($fresh->reserved_until === null || $fresh->reserved_until->gte(now()))) {
                return false;
            }

            if (! $this->transitions->canTransition($fresh->type, $from, $to, $bySystem)) {
                if ($onlyIfOverdue) {
                    return false;
                }

                throw new InvalidOrderTransitionException($fresh->type, $from, $to);
            }

            $note = $this->blankToNull($comment);

            if ($newReservedUntil !== null && $fresh->type === OrderType::Reservation && $to === OrderStatus::Reserved) {
                if ($newReservedUntil->lte(now())) {
                    throw new SalesException(__('sales.errors.reserved_until_past'));
                }

                $fresh->reserved_until = $newReservedUntil;
                $fresh->expiring_notified_at = null;
                $suffix = __('sales.history.new_reserved_until', ['date' => $newReservedUntil->format('d.m.Y H:i')]);
                $note = $note === null ? $suffix : $note.'. '.$suffix;
            }

            // TR-05: input of the status form; with the feature off it is ignored.
            if ($to === OrderStatus::Shipped && $fresh->type === OrderType::Order && $this->desk->tracking_enabled) {
                if ($tracking !== null) {
                    $this->applyTracking($fresh, $tracking, $user);
                }

                if ($this->desk->tracking_required && (blank($fresh->shipping_carrier) || blank($fresh->tracking_number))) {
                    throw new TrackingRequiredException(__('order_desk.tracking.errors.required'));
                }
            }

            // SJ-05: the method that releases a reservation cannot tell «cancelled» from «expired».
            $by = StockContext::by($user, $source);
            $released = $to === OrderStatus::Expired ? $by->withReason(StockMovementReason::ReservationExpired) : $by;

            match (true) {
                $fresh->type === OrderType::Order && $to === OrderStatus::Cancelled => $this->stock->returnForOrder($fresh, $by),
                $fresh->type === OrderType::Reservation && $to === OrderStatus::Completed => $this->stock->completeReservation($fresh, $by),
                $fresh->type === OrderType::Reservation && in_array($to, [OrderStatus::Cancelled, OrderStatus::Expired], true) => $this->stock->releaseReservation($fresh, $released),
                default => null,
            };

            // PM-12: the promo code goes back last (order, products, variants, promo code).
            if (in_array($to, [OrderStatus::Cancelled, OrderStatus::Expired], true)) {
                $this->promos->release($fresh);
                // GC-21: and then the certificate (D-345), once: nothing without an amount.
                if ($this->certificates->restoreAll($fresh, __('certificates.comments.cancel', ['number' => $fresh->number]), $user?->id)) {
                    $this->payments->sync($fresh);
                }

                // LP-18: the points go back last, once: nothing for a request that holds none.
                $this->loyalty->restoreAll($fresh, $user?->id);
            }

            // LP-04: the points of a completed request, once.
            if ($to === OrderStatus::Completed) {
                $this->accrual->accrue($fresh);
            }

            $fresh->status = $to;

            // CR-05: the term of a deferred payment runs from the completion.
            if ($to === OrderStatus::Completed) {
                CreditService::onCompleted($fresh);
            }

            // RV-26: an invisible record written whatever the switches say (NF-89); cleared on leaving the status.
            $fresh->completed_at = $to === OrderStatus::Completed ? now() : null;
            // OE-08: a status change moves the version, so a form opened before it cannot overwrite it.
            $fresh->version = (int) $fresh->version + 1;
            $fresh->updated_by_user_id = $user?->id;
            // OrderStatusChanged below covers the reports.
            $this->assignManager($fresh, $user);
            $fresh->save();

            $this->history($fresh, $from, $to, $user, $note, $source);

            DB::afterCommit(fn () => OrderStatusChanged::dispatch($fresh, $from, $to, $user, $bySystem, $quiet));

            return true;
        }, self::DEADLOCK_ATTEMPTS);

        $order->refresh();

        return $changed;
    }

    /**
     * RP-12 (D-238): the first staff member who acts on a request becomes responsible for it; a set value stays.
     *
     * @return bool whether the manager was assigned now
     */
    private function assignManager(Order $order, ?User $user): bool
    {
        if ($user === null || $order->manager_id !== null) {
            return false;
        }

        $order->manager_id = $user->id;

        return true;
    }

    /**
     * CO-08: the company the viewer buys for, with its rows locked. Nothing is read for a customer without memberships.
     */
    private function actingUnderLock(): ?Membership
    {
        $customer = $this->viewer->customer();

        return $customer !== null && $customer->in_companies ? $this->companies->lockActing($customer) : null;
    }

    /**
     * CO-05: for a request from the product page: the choice this request was priced with must still hold under the
     * lock, otherwise it would be stored for one payer at the prices of another.
     *
     * @throws SalesException
     */
    private function actingAsPriced(): ?Membership
    {
        $chosen = $this->companies->acting($this->viewer->customer())?->companyId;
        $company = $this->actingUnderLock();

        if ($company?->companyId !== $chosen) {
            throw new SalesException(__('b2b.companies.checkout.changed'));
        }

        return $company;
    }

    /**
     * CO-08: a buyer's order above the own limit is refused and nothing is created (the transaction is rolled back).
     *
     * @param  list<Order>  $orders
     *
     * @throws SalesException
     */
    private function assertWithinCompanyLimit(?Membership $company, array $orders): void
    {
        if ($company === null || $company->orderLimit === null || $company->role !== CompanyRole::Buyer) {
            return;
        }

        $limit = Money::fromRubles($company->orderLimit);
        $sum = array_sum(array_map(fn (Order $order): int => Money::fromRubles((string) ($order->total ?? '0')), $orders));

        if ($sum > $limit) {
            throw new SalesException(__('b2b.companies.checkout.over_limit', ['limit' => Money::format($limit)]));
        }
    }

    /**
     * PV-13 г: the value of `orders.phone_verified` of a request created now; throws when the phone has to be verified
     * (guest scenarios, PV-07) or the account is locked (registration «обязательно», PV-13 а) and it is not.
     *
     * @throws SalesException
     */
    private function phoneVerified(string $phone, bool $hasOrder, bool $hasReservation, bool $hasInquiry, int $orderPartTotal): bool
    {
        return $this->phones->assertForRequest($phone, $this->viewer->customer(), PhoneVerificationGate::session(), $hasOrder, $hasReservation, $hasInquiry, $orderPartTotal);
    }

    /**
     * Validates the contact block and returns the normalized phone.
     *
     * @throws SalesException
     */
    private function contact(string $name, string $phone, bool $consent): string
    {
        if (! $consent) {
            throw new SalesException(__('sales.errors.consent_required'));
        }

        if (trim($name) === '') {
            throw new SalesException(__('sales.errors.name_required'));
        }

        return app(PhoneVerificationService::class)->contactPhone($phone) ?? throw new SalesException(__('sales.errors.phone_invalid'));
    }

    /**
     * Locks a product row (and the variant row after it, VR-14) and checks that it is visible on the storefront. A
     * card with variants needs an active variant of its own; a card without variants takes none.
     *
     * @return array{0: Product, 1: ProductVariant|null}
     *
     * @throws SalesException
     */
    private function lockSellable(Product $product, ?int $variantId = null): array
    {
        $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();

        if ($locked === null || ! $this->isSellable($locked)) {
            throw new SalesException(__('sales.errors.product_unavailable'));
        }

        if (! $locked->has_variants) {
            return $variantId === null ? [$locked, null] : throw new SalesException(__('sales.errors.product_unavailable'));
        }

        if ($variantId === null) {
            throw new SalesException(__('variant_storefront.errors.required', ['name' => $locked->name]));
        }

        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->where('product_id', $locked->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first()
            ?? throw new SalesException(__('variant_storefront.errors.unavailable', ['name' => $locked->name]));

        return [$locked, $variant->setRelation('product', $locked)];
    }

    private function isSellable(Product $product): bool
    {
        // CG-14: also the section and category access of the viewer's customer group.
        return ! $product->trashed()
            && $product->is_active
            && $this->tree->isVisible($product->category_id)
            && $this->viewer->access()->canSeeProduct($product);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{product: Product, variant: ProductVariant|null, qty: int, price: int|null, resolved: ResolvedPrice|null, bundle?: BundleCartLine, choice?: string, choiceLabel?: string}>  $lines
     * @param  array<string, mixed>  $promoFields  promo snapshot and attribution (PM-18, PM-24), not mass-assignable
     * @param  TrafficSource|null  $source  where the visitor first came from (AN-16)
     */
    private function createRecord(OrderType $type, array $attributes, string $ip, ?string $userAgent, array $lines, array $promoFields = [], ?PromoResult $promo = null, ?TrafficSource $source = null, ?DiscountResult $discounts = null): Order
    {
        $order = new Order($attributes);
        // TM-05: a request from the Mini App remembers the Telegram account, a guest's too, so that its statuses reach the chat.
        if (($attributes['channel'] ?? null) === OrderChannel::Telegram) {
            $order->telegram_account_id = TelegramMode::accountId();
        }

        $order->uuid = (string) Str::uuid();
        $order->number = $this->numbers->next($type);
        $order->type = $type;
        $order->status = OrderStatus::New;
        $order->consent_at = now();
        $order->consent_ip = $ip;

        // CA-26, GP-12: a request under an account remembers the customer and a snapshot of their group at that moment.
        // A guest's request keeps no snapshot (it is priced for «Гость», GP-13).
        $customer = $this->viewer->customer();

        if ($customer !== null) {
            $group = $this->viewer->group();
            $order->customer_id = $customer->id;
            $order->customer_group_id = $group->exists ? $group->id : null;
            $order->customer_group_name = $group->name;
            // CO-05: an order for a company carries it and its requisites; «as myself» has no payer company.
            $company = $customer->in_companies ? $this->companies->acting($customer) : null;
            $order->customer_company_id = $company?->companyId;
            // CX-10: the payer requisites of the invoice are those of the moment the order is placed.
            $order->payer_snapshot = PayerSnapshot::forBuyer($customer, $company);
        }

        $order->user_agent = $userAgent === null ? null : Str::limit($userAgent, 500, '');
        // AN-16: the source columns are not mass assignable.
        $order->forceFill([...$promoFields, ...($source?->columns() ?? [])])->save();

        $components = [];

        foreach ($lines as $line) {
            $bundle = $line['bundle'] ?? null;

            // The last guard of every sale path: an order or a reservation never takes a bundle without its snapshot.
            if ($bundle === null && $type !== OrderType::Inquiry && $line['product']->isBundle()) {
                throw new SalesException(__('sales.errors.product_unavailable'));
            }

            // VR-12: the snapshot keeps the article, barcode and label of the variant even when it is deleted later.
            $item = $order->items()->make([...$this->snapshots->for($line['product'], $line['variant']),
                // BN-65: a request line has no snapshot, its choice is named here.
                ...(isset($line['choiceLabel']) ? ['variant_label' => $line['choiceLabel']] : []),
                'price' => $line['price'] === null ? null : Money::toRubles($line['price']),
                'qty' => $line['qty'],
                'total' => $line['price'] === null ? null : Money::toRubles($line['price'] * $line['qty']),
                // GP-12: where the unit price comes from, the tier and the retail price at that moment.
                'price_source' => $line['resolved']?->source,
                'tier_min_qty' => $line['resolved']?->tierMinQty,
                'retail_price' => $line['resolved'] === null ? null : Money::toRubles($line['resolved']->retailPrice),
                // PM-18: the share of the promo discount of this line.
                'promo_discount' => Money::toRubles($promo?->discountFor(self::promoKey($line['product'], $line['variant'], $line['choice'] ?? '')) ?? 0),
            ]);
            // DS-18: not mass assignable.
            $item->forceFill([
                'auto_discount' => Money::toRubles($discounts?->lineFor(self::promoKey($line['product'], $line['variant'], $line['choice'] ?? '')) ?? 0),
                // CP-10: the price list the price came from, its name kept as text.
                ...($line['resolved']?->priceListId === null ? [] : ['price_list_id' => $line['resolved']->priceListId, 'price_list_name' => $line['resolved']->priceListName]),
                // BN-66: written only where there is a choice.
                ...(($line['choice'] ?? '') === '' ? [] : ['bundle_choice' => $line['choice']]),
                // WD-05: not mass assignable.
                ...$this->snapshots->measures($line['product'], $line['variant']),
                // BN-32, BN-22: a request line keeps no snapshot (BN-15).
                ...($bundle === null ? [] : ['is_bundle' => true, 'cost_price' => $bundle->cost === null ? null : Money::toRubles($bundle->cost)]),
            ])->save();

            if ($bundle !== null) {
                array_push($components, ...$this->componentRows($item->id, $line, $bundle));
            }
        }

        // BN-34: the snapshots of every bundle of the request in one INSERT.
        if ($components !== []) {
            OrderItemComponent::query()->insert($components);
        }

        // DS-18: the snapshot of the rules that gave a discount.
        foreach ($discounts->rules ?? [] as $position => $applied) {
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

        return $order->load('items');
    }

    /** RV-27: the checkbox counts only while the reminders are on. */
    private function reviewRequestAllowed(CheckoutData $data): bool
    {
        if (! $data->reviewRequest) {
            return false;
        }

        $reviews = app(ReviewSettings::class);

        return $reviews->enabled && $reviews->requests_enabled;
    }

    /**
     * BN-34: the bundle rows of the cart evaluated from the locked models: their version must be the one the pre-read
     * saw, then the live figures are put on the locked card.
     *
     * @param  list<int>  $cartProductIds
     * @param  Collection<int, Product>  $products  locked
     * @param  \Illuminate\Support\Collection<int, ProductVariant>  $variants  locked
     * @return array<int, list<BundlePart>> by bundle id
     *
     * @throws StaleBundleException
     */
    private function bundleParts(array $cartProductIds, Collection $products, \Illuminate\Support\Collection $variants, BundleExpansion $expansion): array
    {
        $bundles = [];

        foreach ($cartProductIds as $id) {
            $product = $products->get($id);

            // A bundle that cannot be sold is dropped by the ordinary check of the row; every other one must have the
            // composition that was read.
            if ($product !== null && $product->isBundle() && $this->isSellable($product)) {
                if (! $expansion->isCurrent($product->id, $product->bundle_version)) {
                    throw new StaleBundleException;
                }

                $bundles[$product->id] = $product;
            }
        }

        if ($bundles === []) {
            return [];
        }

        $parts = $this->bundleLoader->assemble($expansion->rows, $products, $variants);

        foreach ($bundles as $id => $bundle) {
            // A choosable composition is judged per line, with the chosen variants.
            if (BundleChoice::open($parts[$id] ?? []) === []) {
                $this->bundleAvailability->hydrate($bundle, $this->bundleAvailability->evaluate($bundle, $parts[$id] ?? []));
            }
        }

        return array_replace(array_fill_keys(array_keys($bundles), []), $parts);
    }

    /**
     * @param  list<BundlePart>  $parts
     */
    private function bundleLine(array $parts, CustomerGroup $group, PriceBook $book): BundleCartLine
    {
        $prices = [];
        $sum = 0;

        foreach ($parts as $part) {
            $unit = $part->unit();
            $price = $unit === null ? 0 : $this->resolver->resolve($unit, $group, 1, $book)->unitPrice;
            $prices[] = $price;
            $sum += $price * $part->qty;
        }

        return new BundleCartLine($parts, $prices, $sum, $this->bundlePricer->cost($parts));
    }

    /**
     * The «old price» a code or a rule sees (PM-05): of a bundle the sum of its parts when the setting says so (BN-21).
     *
     * @param  array{price: int, resolved: ResolvedPrice, bundle?: BundleCartLine, choice?: string}  $line
     */
    private function oldPriceOf(array $line): ?int
    {
        return isset($line['bundle']) && ! $line['resolved']->isContract()
            ? $line['bundle']->oldPrice($line['price'], $this->bundleFeatures->countsAsDiscounted())
            : PromoLine::oldPriceOf($line['resolved']);
    }

    /**
     * BN-32, BN-33: the snapshot rows of one bundle line, its total split between the components.
     *
     * @param  array{qty: int, price: int|null}  $line
     * @return list<array<string, mixed>>
     */
    private function componentRows(int $itemId, array $line, BundleCartLine $bundle): array
    {
        $labels = $this->variantLabels->forMany(array_values(array_filter(array_map(fn (BundlePart $part): ?ProductVariant => $part->variant, $bundle->parts))));
        $shares = $this->allocator->allocate((int) $line['price'] * $line['qty'], array_map(
            fn (BundlePart $part, int $price): array => ['base' => $price * $part->qty, 'units' => $part->qty],
            $bundle->parts,
            $bundle->prices,
        ));
        $rows = [];

        foreach ($bundle->parts as $position => $part) {
            // NF-161: never an unresolved row in a snapshot.
            $part->assertResolved();
            $product = $part->product ?? throw new SalesException(__('sales.errors.product_unavailable'));
            $variant = $part->variant;
            $cost = $variant->cost_price ?? $product->cost_price;

            $rows[] = [
                'order_item_id' => $itemId,
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'sku' => $variant !== null ? $variant->sku : $product->sku,
                'name' => Str::limit($product->name, 500, ''),
                'variant_label' => $variant === null ? null : (mb_substr($labels[$variant->id] ?? '', 0, 150) ?: null),
                'unit' => $product->unit,
                'unit_qty' => $part->qty,
                'qty' => $part->qty * $line['qty'],
                'amount' => Money::toRubles($shares[$position]),
                'cost_price' => $cost,
                'stock_applied_qty' => 0,
                'returned_qty' => 0,
                'position' => $position,
            ];
        }

        return $rows;
    }

    /**
     * BN-34: a composition changed under the hands: read it again and try once more.
     *
     * @template T
     *
     * @param  Closure(): T  $attempt
     * @param  Closure(): void  $reload
     * @return T
     *
     * @throws CartChangedException
     * @throws SalesException
     */
    private function retryStaleBundle(Closure $attempt, Closure $reload): mixed
    {
        try {
            return $attempt();
        } catch (StaleBundleException) {
            $reload();

            try {
                return $attempt();
            } catch (StaleBundleException) {
                throw new CartChangedException([__('bundles.checkout.changed')]);
            }
        }
    }

    /**
     * BN-35: «Комплект „…“: не хватает товара „…“» when the short unit is a component of a bundle of the cart.
     *
     * @return array{string, int|null} the message and the cart row of the bundle
     */
    private function bundleShortage(int $cartId, InsufficientStockException $e, BundleExpansion $expansion): array
    {
        $variantId = $e->stockable->stockVariantId();

        foreach (array_keys($expansion->rows) as $bundleId) {
            if (! $expansion->contains($bundleId, $e->product->id, $variantId)) {
                continue;
            }

            $rows = CartItem::query()->where('cart_id', $cartId)->where('product_id', $bundleId)->with('product')->orderBy('id')->get();
            // Of several lines of one bundle, the one that chose the short variant.
            $row = $rows->first(fn (CartItem $item): bool => (BundleChoice::parse($item->bundle_choice)[$e->product->id] ?? null) === $variantId) ?? $rows->first();

            if ($row !== null && $row->product !== null) {
                return [__('bundles.checkout.short', ['bundle' => $row->product->name, 'name' => $e->stockable->stockName(), 'available' => $e->available]), $row->id];
            }
        }

        return [$e->getMessage(), null];
    }

    /**
     * {@see lockSellable()} for a reservation, with the components of a bundle locked in the common order.
     *
     * @param  array<int, int>  $choice
     * @return array{Product, ProductVariant|null, array{parts: list<BundlePart>, book: PriceBook}|null}
     *
     * @throws SalesException
     * @throws StaleBundleException
     */
    private function lockForReservation(Product $product, ?int $variantId, BundleExpansion $expansion, array $choice): array
    {
        if (! $product->isBundle()) {
            if ($choice !== []) {
                throw new SalesException(__('bundles.choice.unavailable'));
            }

            [$locked, $variant] = $this->lockSellable($product, $variantId);

            return [$locked, $variant, null];
        }

        if ($expansion->versions === []) {
            throw new SalesException(__('sales.errors.product_unavailable'));
        }

        // NF-142: the bundle and the products of its components in one query, then the variants.
        $products = Product::withTrashed()->whereIn('id', [$product->id, ...$expansion->productIds()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $ids = array_values(array_unique([...$expansion->variantIds(), ...array_filter(array_values($choice))]));
        $variants = $ids === [] ? collect() : ProductVariant::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $locked = $products->get($product->id);

        if ($locked === null || ! $this->isSellable($locked) || $variantId !== null) {
            throw new SalesException(__('sales.errors.product_unavailable'));
        }

        $this->bundleFeatures->syncUnderLock();
        $parts = $this->bundleParts([$locked->id], $products, $variants, $expansion)[$locked->id] ?? [];

        if ($choice !== [] || BundleChoice::open($parts) !== []) {
            $resolved = $this->bundleChoice->resolve($parts, $choice)
                ?? throw new SalesException($this->bundleChoice->refusal($parts, $choice));

            if (! $this->bundleChoice->isOpenTo($parts, $this->isSellable(...))) {
                throw new SalesException(__('bundles.cart.unavailable'));
            }

            $parts = $resolved;
            $locked = $this->bundleChoice->card($locked, $resolved);
        }

        $units = array_values(array_filter(array_map(fn (BundlePart $part) => $part->unit(), $parts)));

        return [$locked, null, ['parts' => $parts, 'book' => $this->resolver->preload([$locked, ...$units], $this->viewer->group())]];
    }

    /**
     * The key of an order line in {@see PromoLine} and {@see PromoResult::$lineDiscounts}: card and variant id, and the
     * choice of a bundle line (two lines of one bundle differ by it).
     */
    private static function promoKey(Product $product, ?ProductVariant $variant, string $choice = ''): string
    {
        return $product->id.':'.($variant === null ? 0 : $variant->id).($choice === '' ? '' : ':'.$choice);
    }

    private function finishCreate(Order $order): Order
    {
        // A new request is created by the customer (checkout, inquiry, reservation).
        $this->history($order, null, OrderStatus::New, null, null, StatusChangeSource::Customer);

        DB::afterCommit(fn () => OrderCreated::dispatch($order));

        return $order->refresh()->load('items');
    }

    /**
     * Without an explicit source a change by a staff member is `admin`, one without a user is `system` (TS-03).
     */
    private function history(Order $order, ?OrderStatus $from, OrderStatus $to, ?User $user, ?string $comment, ?StatusChangeSource $source = null): void
    {
        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $user?->id,
            'source' => $source ?? ($user !== null ? StatusChangeSource::Admin : StatusChangeSource::System),
            'comment' => $comment,
            'created_at' => now(),
        ]);
    }

    /**
     * The contact e-mail of a request in canonical ASCII form (see EmailNormalizer), null when none was given.
     *
     * @throws SalesException the address has no canonical form
     */
    private function canonicalEmail(?string $value): ?string
    {
        $value = $this->blankToNull($value);

        if ($value === null) {
            return null;
        }

        return EmailNormalizer::normalize($value) ?? throw new SalesException(__('validation.canonical_email', ['attribute' => __('storefront_sales.fields.email')]));
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
