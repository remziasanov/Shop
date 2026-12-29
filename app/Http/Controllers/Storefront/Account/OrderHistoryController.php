<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\Order;
use App\Services\B2b\Credit\CreditService;
use App\Services\Cart\CartService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\CustomerOrderHistory;
use App\Services\Delivery\Shipments\ShipmentHistory;
use App\Services\Export\CustomerOrdersExporter;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyNotices;
use App\Services\Orders\PaymentSummary;
use App\Services\Orders\TrackingLink;
use App\Services\Reviews\ReviewCabinet;
use App\Services\Segments\CountedOrders;
use App\Settings\ReviewSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Order history of the cabinet (CA-11, CA-13, CA-28): requests of all types of the signed-in customer, a detail page
 * addressed by UUID and «Повторить заказ». A UUID of someone else's request, or of none, is a 404, never a 403.
 */
class OrderHistoryController extends Controller
{
    use RendersAccountPages;

    public function index(Request $request, CustomerOrderHistory $history): View
    {
        $customer = $this->currentCustomer($request);
        $filters = [
            'type' => $this->query($request, 'type'),
            'status' => $this->query($request, 'status'),
            'created_from' => $this->query($request, 'from'),
            'created_until' => $this->query($request, 'until'),
        ];
        $sort = $this->query($request, 'sort') === 'asc' ? 'asc' : 'desc';

        $orders = $history->paginate($customer, $filters, $sort, max(1, (int) $request->query('page', 1)));

        // CX-01: quick periods of the export form end today (a rolling month, quarter and year).
        $today = CarbonImmutable::today();

        return $this->page('orders', __('account.orders.title'), [
            'exportPresets' => [
                'month' => $today->subMonthsNoOverflow()->addDay()->toDateString(),
                'quarter' => $today->subMonthsNoOverflow(3)->addDay()->toDateString(),
                'year' => $today->subYearNoOverflow()->addDay()->toDateString(),
            ],
            'exportToday' => $today->toDateString(),
            'orders' => $orders->withQueryString(),
            // PS-08: the status badge of the list.
            'showPayment' => CustomerOrdersExporter::showsPayment(),
            // RT-20: the «Возврат» badge.
            'showReturns' => CustomerOrdersExporter::showsReturns(),
            'types' => OrderType::options(),
            'statuses' => OrderStatus::options(),
            'filters' => [
                'type' => $filters['type'],
                'status' => $filters['status'],
                'from' => $filters['created_from'],
                'until' => $filters['created_until'],
                'sort' => $sort,
            ],
        ]);
    }

    /** TC-04: the page of the last completed order of the signed-in customer, or the list. */
    public function latest(Request $request): RedirectResponse
    {
        // SG-03: what «Повторите заказ» is about.
        $customer = $this->currentCustomer($request);
        $query = CountedOrders::constrain(DB::table('orders'))->where('orders.customer_id', $customer->id);
        // CO-04: not an order of a company that is closed to the customer now.
        app(CompanyAccess::class)->constrainOrders($query, $customer);
        $uuid = $query->orderByRaw(CountedOrders::DATE.' desc')->orderByDesc('orders.id')->value('orders.uuid');

        return $uuid === null ? redirect()->route('customer.orders') : redirect()->route('customer.orders.show', $uuid);
    }

    public function show(Request $request, string $uuid, CustomerOrderHistory $history): View
    {
        $customer = $this->currentCustomer($request);
        $order = $this->ownOrder($request, $uuid, $history);
        // CO-04: an order of a company placed by another member shows its author and nothing personal of theirs.
        $own = $order->customer_id === $customer->id;

        return $this->page('order', $order->number, [
            'order' => $order,
            'company' => $order->companyName(),
            'author' => $own || $order->customer_company_id === null ? null : ($order->customer->name ?? CustomerAnonymizer::DELETED_NAME),
            // LP-09, LP-01: nothing about the accrual while points are off.
            'accruedLine' => $own && app(LoyaltyFeatures::class)->enabled() ? app(LoyaltyNotices::class)->accruedLine($order) : null,
            // PS-08, TR-07: the «Оплата» and «Доставка» blocks, null while there is nothing to show.
            'payment' => CustomerOrdersExporter::showsPayment() && $order->type !== OrderType::Inquiry ? PaymentSummary::of($order) : null,
            'tracking' => app(TrackingLink::class)->block($order),
            // TK-06: the delivery history, null while tracking is off.
            'history' => app(ShipmentHistory::class)->block($order),
            // RT-20: posted returns only, without the reason, the comment or the author; the money state with PS-08.
            'returns' => CustomerOrdersExporter::showsReturns() ? $history->returns($order) : collect(),
            'showRefundState' => CustomerOrdersExporter::showsPayment(),
            // CR-07: «Оплатить до» of an order with deferred payment.
            'creditDue' => $order->credit_account_id !== null && $order->payment_due_at !== null && $order->status !== OrderStatus::Cancelled
                && app(CreditService::class)->enabled() && PaymentSummary::of($order)->remaining() > 0 ? $order->payment_due_at : null,
            'canRepeat' => in_array($order->type, [OrderType::Order, OrderType::Reservation], true),
            // CX-10: the blank / invoice button only for a group with the flag, and only where there are prices.
            'canDownloadBlank' => app(CompanyAccess::class)->blankAllowed($customer, $order) && $order->total !== null && app(OrderPdfRenderer::class)->unavailableReason($order) === null,
            // RV-22: «Оставить отзыв» / «Ваш отзыв» next to the positions of a completed request.
            'reviewMarks' => $own && app(ReviewSettings::class)->enabled ? app(ReviewCabinet::class)->orderMarks($customer, $order) : [],
        ]);
    }

    /**
     * CA-13: the available positions go to the cart, the report is shown on the cart page.
     */
    public function repeat(Request $request, string $uuid, CustomerOrderHistory $history, CartService $carts): RedirectResponse
    {
        $order = $this->ownOrder($request, $uuid, $history);
        $report = $carts->addFromOrder($carts->getOrCreate($request), $order);

        return redirect()->route('cart')->with('reorder_report', $report->summary());
    }

    private function ownOrder(Request $request, string $uuid, CustomerOrderHistory $history): Order
    {
        $customer = $this->currentCustomer($request);
        $order = $history->find($customer, $uuid);

        abort_unless($order !== null && Gate::forUser($customer)->allows('viewAsCustomer', $order), 404);

        return $order;
    }

    private function query(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
