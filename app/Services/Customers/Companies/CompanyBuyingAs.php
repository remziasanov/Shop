<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Exceptions\CompanyException;
use App\Models\Cart;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * CO-05 «Покупаю как: себя / компания»: the choice lives on the customer and on the cart.
 */
final class CompanyBuyingAs
{
    public function __construct(private readonly CompanyAccess $access) {}

    /**
     * @param  int|null  $companyId  null = as myself
     *
     * @throws CompanyException
     */
    public function choose(Customer $customer, ?int $companyId): void
    {
        if (! $this->access->participates($customer)) {
            throw new CompanyException(__('b2b.companies.errors.unavailable'));
        }

        if ($companyId !== null && ! isset($this->access->orderable($customer)[$companyId])) {
            throw new CompanyException(__('b2b.companies.errors.unavailable'));
        }

        $customer->forceFill(['active_company_id' => $companyId]);
        DB::table('customers')->where('id', $customer->id)->update(['active_company_id' => $companyId]);
        $customer->syncOriginalAttribute('active_company_id');
        Cart::query()->where('customer_id', $customer->id)->toBase()->update(['customer_company_id' => $companyId]);
    }
}
