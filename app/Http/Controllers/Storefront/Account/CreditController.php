<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Models\Order;
use App\Services\B2b\Credit\CreditDebt;
use App\Services\B2b\Credit\CreditService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Export\OrderPdfRenderer;
use App\Services\Pricing\ContractPrices;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * CR-07: «Отсрочка платежа», the own or the company's by «Покупаю как»; also in the Mini App. A buyer without terms has
 * no such page. The orders listed follow the roles (CO-04).
 */
class CreditController extends Controller
{
    use RendersAccountPages;

    private const PER_PAGE = 50;

    public function __invoke(Request $request, CreditService $credit, CompanyAccess $companies, OrderPdfRenderer $pdf): View
    {
        $customer = $this->currentCustomer($request);
        $account = $credit->accountForCabinet($customer);
        abort_if($account === null, 404);
        $figures = $credit->figures($account);
        $limit = Money::fromRubles($account->credit_limit);
        $query = CreditDebt::unpaid(Order::query()->where('orders.credit_account_id', $account->id)->where('orders.status', '!=', OrderStatus::Cancelled->value));
        $companies->constrainOrders($query, $customer);
        $orders = $query->orderByRaw('orders.payment_due_at IS NULL')->orderBy('orders.payment_due_at')->orderBy('orders.id')->paginate(self::PER_PAGE);

        return $this->page('credit', __('b2b.credit.title'), [
            'company' => $account->customer_company_id === null ? null : $companies->acting($customer)?->name,
            'limit' => $limit,
            'figures' => $figures,
            'available' => $account->is_active ? $figures->available($limit) : 0,
            'inactive' => ! $account->is_active,
            'term' => $account->term_days,
            'orders' => $orders,
            'today' => ContractPrices::today(),
            // CX-11: the invoice where the group of the purchase has it.
            'invoices' => collect($orders->items())->mapWithKeys(fn (Order $order): array => [
                $order->id => $companies->blankAllowed($customer, $order) && $pdf->unavailableReason($order) === null,
            ]),
        ]);
    }
}
