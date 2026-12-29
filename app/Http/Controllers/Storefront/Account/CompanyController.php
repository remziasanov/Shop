<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\CompanyMemberStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Http\Requests\Account\CompanyRequest;
use App\Models\CompanyMember;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\CustomerCompanyService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Company requisites (CA-10): one set per customer; with several companies on, their list (CO-03).
 */
class CompanyController extends Controller
{
    use RendersAccountPages;

    public function show(Request $request, CustomerCompanyService $companies, CompanyAccess $access): View
    {
        $customer = $this->currentCustomer($request);

        // CO-03: with several companies on, the same address is the list «Компании».
        if ($access->enabled()) {
            return $this->page('companies', __('b2b.companies.title'), [
                'companies' => $access->memberships($customer),
                'pending' => CompanyMember::query()->where('customer_id', $customer->id)
                    ->where('status', CompanyMemberStatus::PendingApproval->value)->with('company')->get(),
            ]);
        }

        return $this->page('company', __('account.company.title'), [
            'company' => $companies->find($customer),
        ]);
    }

    public function save(CompanyRequest $request, CustomerCompanyService $companies, CompanyAccess $access): RedirectResponse
    {
        abort_if($access->enabled(), 404);
        $companies->save($this->currentCustomer($request), $request->companyData());

        return redirect()->route('customer.company')->with('status', __('account.company.saved'));
    }

    public function destroy(Request $request, CustomerCompanyService $companies, CompanyAccess $access): RedirectResponse
    {
        abort_if($access->enabled(), 404);
        $companies->delete($this->currentCustomer($request));

        return redirect()->route('customer.company')->with('status', __('account.company.deleted'));
    }
}
