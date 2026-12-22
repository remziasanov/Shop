<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Services\Stock\BackInStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Отменить» of «Жду поступления» (BS-09). Somebody else's request is a 404 (CA-28).
 */
class CancelStockSubscriptionController extends Controller
{
    use RendersAccountPages;

    public function __invoke(Request $request, int $subscription, BackInStockService $service): RedirectResponse
    {
        abort_unless($service->cancel($this->currentCustomer($request), $subscription), 404);

        return redirect()->route('customer.notifications')->with('status', __('back_in_stock.account.cancelled'));
    }
}
