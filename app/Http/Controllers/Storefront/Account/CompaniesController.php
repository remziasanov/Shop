<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Exceptions\CompanyException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Http\Requests\Account\CompanyInviteRequest;
use App\Http\Requests\Account\CompanyRequest;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\CompanyInvitationService;
use App\Services\Customers\Companies\CompanyMemberService;
use App\Services\Customers\Companies\CompanyService;
use App\Services\Customers\Companies\Membership;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CO-03, CO-04: one company of the cabinet. A company the customer is no member of is a 404, an action above the role a
 * 403.
 */
class CompaniesController extends Controller
{
    use RendersAccountPages;

    public function __construct(private readonly CompanyAccess $access) {}

    public function show(Request $request, int $company, CompanyService $companies): View
    {
        $customer = $this->currentCustomer($request);
        $membership = $this->membership($request, $company);
        $manages = $membership->role->mayManage();
        $record = CustomerCompany::query()->findOrFail($company);
        // CO-10: members see each other's name, e-mail and role only; invitations are for managers.
        $members = CompanyMember::query()->where('customer_company_id', $company)
            ->when(! $manages, fn ($query) => $query->where('status', CompanyMemberStatus::Active->value))
            ->with('customer')->orderBy('id')->get();

        return $this->page('company-show', $record->name, [
            'company' => $record,
            'membership' => $membership,
            'manages' => $manages,
            'members' => $members,
            'deletable' => $manages && $companies->deletable($record),
            'me' => $customer->id,
            'verified' => $customer->hasVerifiedEmail(),
            'roles' => CompanyRole::options(),
        ]);
    }

    public function store(CompanyRequest $request, CompanyService $companies): RedirectResponse
    {
        return $this->run(function () use ($request, $companies): RedirectResponse {
            $company = $companies->create($this->currentCustomer($request), $request->companyData());

            return redirect()->route('customer.companies.show', $company->id)->with('status', __('b2b.companies.added'));
        });
    }

    public function update(CompanyRequest $request, int $company, CompanyService $companies): RedirectResponse
    {
        return $this->done($company, fn () => $companies->update($this->currentCustomer($request), $company, $request->companyData()), __('account.company.saved'));
    }

    public function archive(Request $request, int $company, CompanyService $companies): RedirectResponse
    {
        $archived = $request->boolean('archived', true);

        return $this->done($company, fn () => $companies->setArchived($this->currentCustomer($request), $company, $archived),
            __($archived ? 'b2b.companies.archived' : 'b2b.companies.restored'));
    }

    public function destroy(Request $request, int $company, CompanyService $companies): RedirectResponse
    {
        return $this->run(function () use ($request, $company, $companies): RedirectResponse {
            $companies->delete($this->currentCustomer($request), $company);

            return redirect()->route('customer.company')->with('status', __('b2b.companies.deleted'));
        });
    }

    public function invite(CompanyInviteRequest $request, int $company, CompanyInvitationService $invitations): RedirectResponse
    {
        return $this->done($company, fn () => $invitations->invite(
            $this->currentCustomer($request),
            $company,
            (string) $request->validated('email'),
            CompanyRole::from((string) $request->validated('role')),
        ), __('b2b.companies.invited'));
    }

    public function member(Request $request, int $company, int $member, CompanyMemberService $members): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::enum(CompanyRole::class)],
            'sees_all_orders' => ['nullable', 'boolean'],
            'order_limit' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->done($company, fn () => $members->update($this->currentCustomer($request), $company, $member, [
            'role' => CompanyRole::from((string) $data['role']),
            'sees_all_orders' => $request->boolean('sees_all_orders'),
            'order_limit' => $data['order_limit'] ?? null,
        ]), __('b2b.companies.member_saved'));
    }

    public function remove(Request $request, int $company, int $member, CompanyMemberService $members): RedirectResponse
    {
        return $this->done($company, fn () => $members->remove($this->currentCustomer($request), $company, $member), __('b2b.companies.member_removed'));
    }

    public function transfer(Request $request, int $company, int $member, CompanyMemberService $members): RedirectResponse
    {
        return $this->done($company, fn () => $members->transfer($this->currentCustomer($request), $company, $member), __('b2b.companies.transferred'));
    }

    public function notify(Request $request, int $company, CompanyMemberService $members): RedirectResponse
    {
        return $this->done($company, fn () => $members->setNotify($this->currentCustomer($request), $company, $request->boolean('notify_on_orders')), __('b2b.companies.member_saved'));
    }

    public function leave(Request $request, int $company, CompanyMemberService $members): RedirectResponse
    {
        $this->membership($request, $company);

        return $this->run(function () use ($request, $company, $members): RedirectResponse {
            $members->leave($this->currentCustomer($request), $company);

            return redirect()->route('customer.company')->with('status', __('b2b.companies.left'));
        });
    }

    private function membership(Request $request, int $company): Membership
    {
        return $this->access->membership($this->currentCustomer($request), $company) ?? abort(404);
    }

    private function done(int $company, Closure $action, string $status): RedirectResponse
    {
        return $this->run(function () use ($company, $action, $status): RedirectResponse {
            $action();

            return redirect()->route('customer.companies.show', $company)->with('status', $status);
        });
    }

    /**
     * @param  Closure(): RedirectResponse  $action
     */
    private function run(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (CompanyException $e) {
            return back()->withInput()->withErrors([$e->field => $e->getMessage()]);
        } catch (AuthorizationException) {
            abort(403);
        } catch (ModelNotFoundException) {
            abort(404);
        }
    }
}
