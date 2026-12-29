<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Exceptions\CompanyException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Services\Access\ViewerContext;
use App\Services\Cart\CartService;
use App\Services\Customers\Companies\CompanyBuyingAs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * CO-05: «Покупаю как». When the prices of the cart move, a switch from the checkout leads to the cart with its
 * «Цены изменились» warning.
 */
class BuyingAsController extends Controller
{
    use RendersAccountPages;

    public function __invoke(Request $request, CompanyBuyingAs $buying, CartService $carts, ViewerContext $viewer): RedirectResponse
    {
        $data = $request->validate(['company' => ['nullable', 'integer', 'min:1']]);

        try {
            $buying->choose($this->currentCustomer($request), isset($data['company']) ? (int) $data['company'] : null);
        } catch (CompanyException $e) {
            return back()->withErrors(['company' => $e->getMessage()]);
        }

        if (parse_url(url()->previous(), PHP_URL_PATH) === parse_url(route('checkout'), PHP_URL_PATH)) {
            $viewer->beginRequest();
            $cart = $carts->current($request);

            if ($cart !== null && $carts->summary($cart)->hasChanges) {
                return redirect()->route('cart');
            }
        }

        return back();
    }
}
