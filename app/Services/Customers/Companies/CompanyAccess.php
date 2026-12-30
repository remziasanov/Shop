<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyGroupSource;
use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyPointsMode;
use App\Enums\CompanyRole;
use App\Models\Cart;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Settings\B2bSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CO-04: the one place that decides what a customer may do in a company. The memberships are read once per request;
 * a customer without any (`customers.in_companies` false) costs no query on the storefront (NF-176). While the
 * function is off nothing of the members is read (CO-01).
 */
final class CompanyAccess
{
    /** @var array<int, array<int, Membership>> by customer id, then company id */
    private array $memo = [];

    private ?object $request = null;

    public function enabled(): bool
    {
        return app(B2bSettings::class)->companies_enabled;
    }

    /** True when the customer takes part in companies and the function is on; reads nothing otherwise. */
    public function participates(?Customer $customer): bool
    {
        return $customer !== null && $customer->in_companies && $this->enabled();
    }

    public function flush(): void
    {
        $this->memo = [];
    }

    /**
     * The active memberships of the customer, by company id.
     *
     * @return array<int, Membership>
     */
    public function memberships(Customer $customer): array
    {
        if ($this->request !== request()) {
            $this->request = request();
            $this->memo = [];
        }

        return $this->memo[$customer->id] ??= $this->read($customer->id);
    }

    public function membership(Customer $customer, int $companyId): ?Membership
    {
        return $this->memberships($customer)[$companyId] ?? null;
    }

    /**
     * CO-05: the company the customer buys for now; null means «as myself».
     */
    public function acting(?Customer $customer): ?Membership
    {
        if (! $this->participates($customer) || $customer === null || $customer->active_company_id === null) {
            return null;
        }

        $membership = $this->membership($customer, $customer->active_company_id);

        return $membership !== null && $membership->mayOrder() ? $membership : null;
    }

    /**
     * The companies the customer may place orders for.
     *
     * @return array<int, Membership>
     */
    public function orderable(Customer $customer): array
    {
        return array_filter($this->memberships($customer), fn (Membership $m): bool => $m->mayOrder());
    }

    /**
     * As {@see acting()} inside the checkout transaction: the company and the member row are locked (shared), so a
     * concurrent removal or block waits or is seen (CO-08).
     */
    public function lockActing(Customer $customer): ?Membership
    {
        $acting = $this->acting($customer);

        if ($acting === null) {
            return null;
        }

        $this->lockMembership($customer, $acting);

        return $this->acting($customer);
    }

    /**
     * The same for one company the customer may order for, whatever they act for now (a manual order).
     */
    public function lockOrderable(Customer $customer, int $companyId): ?Membership
    {
        $membership = $this->orderable($customer)[$companyId] ?? null;

        if ($membership === null) {
            return null;
        }

        $this->lockMembership($customer, $membership);

        return $this->orderable($customer)[$companyId] ?? null;
    }

    /** Shared locks of the company and the member row, then the memberships are read again as committed. */
    private function lockMembership(Customer $customer, Membership $membership): void
    {
        CustomerCompany::query()->whereKey($membership->companyId)->sharedLock()->first();
        CompanyMember::query()->whereKey($membership->memberId)->sharedLock()->first();
        $this->memo[$customer->id] = $this->read($customer->id, lock: true);
    }

    /**
     * CO-06: the group of a purchase for the company; null means «Розница» (the group of a blocked main manager is not
     * passed on).
     */
    public function groupIdFor(Customer $customer, Membership $membership): ?int
    {
        if ($membership->pinnedGroupId !== null) {
            return $membership->pinnedGroupId;
        }

        if (app(B2bSettings::class)->company_group_source === CompanyGroupSource::Own) {
            return $customer->customer_group_id;
        }

        return $membership->managerBlocked ? null : $membership->managerGroupId;
    }

    /**
     * CO-06, CG-16: the group a purchase for the company is priced with; a deactivated group gives «Розница».
     */
    public function group(Customer $customer, Membership $membership): CustomerGroup
    {
        $id = $this->groupIdFor($customer, $membership);
        $group = $id === null ? null : CustomerGroup::query()->withPriceData()->find($id);

        return $group !== null && $group->is_active ? $group : CustomerGroup::retail();
    }

    /** CO-05: no points for the orders of companies when the shop chose so. */
    public function pointsBlocked(?Customer $customer): bool
    {
        return $this->acting($customer) !== null && app(B2bSettings::class)->company_points === CompanyPointsMode::None;
    }

    /**
     * CO-04, CA-28: keeps only the orders the customer may see: the personal ones and, for every company, all orders or
     * the own ones by role. While the function is off, the orders of the customer as before the stage.
     *
     * @param  Builder<Order>|\Illuminate\Database\Query\Builder  $query
     */
    public function constrainOrders(Builder|\Illuminate\Database\Query\Builder $query, Customer $customer): void
    {
        if (! $this->enabled()) {
            $query->where('orders.customer_id', $customer->id);

            return;
        }

        $all = [];
        $ownOnly = [];

        if ($customer->in_companies) {
            foreach ($this->memberships($customer) as $companyId => $membership) {
                $membership->seesAll() ? $all[] = $companyId : $ownOnly[] = $companyId;
            }
        }

        $query->where(function ($where) use ($customer, $all, $ownOnly): void {
            $where->where(function ($own) use ($customer, $ownOnly): void {
                $own->where('orders.customer_id', $customer->id)->where(function ($company) use ($customer, $ownOnly): void {
                    $company->whereNull('orders.customer_company_id');

                    if ($customer->in_companies) {
                        $company->orWhereIn('orders.customer_company_id', $ownOnly);
                    } else {
                        // No membership other than the own single company: decided without a query of its own.
                        $company->orWhereIn('orders.customer_company_id', fn ($sub) => $sub->select('id')->from('customer_companies')->where('customer_id', $customer->id));
                    }
                });
            });

            if ($all !== []) {
                $where->orWhereIn('orders.customer_company_id', $all);
            }
        });
    }

    /**
     * CX-10: the invoice / blank by the group of the purchase: for an order of a company the company's group (CO-06).
     */
    public function blankAllowed(Customer $customer, Order $order): bool
    {
        $group = null;

        if ($order->customer_company_id !== null && $this->participates($customer)) {
            $membership = $this->membership($customer, $order->customer_company_id);
            $groupId = $membership === null ? null : $this->groupIdFor($customer, $membership);
            $group = $groupId === null ? CustomerGroup::retail() : CustomerGroup::query()->find($groupId);
        }

        return ($group !== null && $group->is_active ? $group : $customer->effectiveGroup())->allow_order_blank === true;
    }

    public function canSeeOrder(Customer $customer, Order $order): bool
    {
        if (! $this->enabled() || $order->customer_company_id === null) {
            return $order->customer_id !== null && $order->customer_id === $customer->id;
        }

        $membership = $this->membership($customer, $order->customer_company_id);

        return $membership !== null && ($membership->seesAll() || $order->customer_id === $customer->id);
    }

    /**
     * Recomputes `customers.in_companies` (NF-176) and drops a «buying as» choice that no longer works. A customer who
     * stops being a plain single-company buyer keeps buying for the own company, as CA-10 did.
     *
     * @param  iterable<int|null>  $customerIds
     */
    public function refresh(iterable $customerIds): void
    {
        foreach (array_unique(array_filter([...$customerIds])) as $id) {
            $row = DB::table('customers')->where('id', $id)->first(['id', 'in_companies', 'active_company_id']);

            if ($row === null) {
                continue;
            }

            $memberships = $this->read((int) $id);
            $flag = $memberships !== [] && ! $this->plain((int) $id, $memberships);
            $active = $row->active_company_id === null ? null : (int) $row->active_company_id;

            if (! $flag) {
                $active = null;
            } elseif (! (bool) $row->in_companies && $active === null) {
                foreach ($memberships as $companyId => $membership) {
                    if ($membership->primaryManagerId === (int) $id && $membership->mayOrder()) {
                        $active = $companyId;

                        break;
                    }
                }
            } elseif ($active !== null && ! (($memberships[$active] ?? null)?->mayOrder() ?? false)) {
                $active = null;
            }

            DB::table('customers')->where('id', $id)->update(['in_companies' => $flag, 'active_company_id' => $active]);
            // The cart only mirrors the choice and nothing reads it under a lock. It is written after commit: a checkout
            // holds its cart and then waits for the company, so writing carts under the company lock would deadlock.
            DB::afterCommit(fn () => Cart::query()->where('customer_id', $id)->toBase()->update(['customer_company_id' => $active]));
            unset($this->memo[$id]);
        }
    }

    /**
     * Recomputes everybody who takes part in the company.
     */
    public function refreshCompany(int $companyId): void
    {
        $this->refresh([
            ...CompanyMember::query()->where('customer_company_id', $companyId)->whereNotNull('customer_id')->pluck('customer_id')->map(intval(...))->all(),
            (int) CustomerCompany::query()->whereKey($companyId)->value('customer_id'),
        ]);
    }

    /**
     * Only the own single company and nothing that the plain CA-10 behaviour would not know.
     *
     * @param  array<int, Membership>  $memberships
     */
    private function plain(int $customerId, array $memberships): bool
    {
        if (count($memberships) !== 1) {
            return false;
        }

        $only = reset($memberships);

        return $only->role === CompanyRole::Owner && $only->primaryManagerId === $customerId && $only->usable()
            && $only->priceListId === null && $only->pinnedGroupId === null
            // CR-02: the terms of a company work only for a purchase «as the company».
            && ! DB::table('credit_accounts')->where('customer_company_id', $only->companyId)->exists()
            && ! CompanyMember::query()->where('customer_company_id', $only->companyId)->where('id', '!=', $only->memberId)
                ->where('status', '!=', CompanyMemberStatus::Invited->value)->exists()
            && ! DB::table('orders')->where('customer_company_id', $only->companyId)
                ->where(fn ($query) => $query->whereNull('customer_id')->orWhere('customer_id', '!=', $customerId))->exists();
    }

    /**
     * @return array<int, Membership>
     */
    private function read(int $customerId, bool $lock = false): array
    {
        $query = DB::table('company_members as m')
            ->join('customer_companies as c', 'c.id', '=', 'm.customer_company_id')
            ->where('m.customer_id', $customerId)
            ->where('m.status', CompanyMemberStatus::Active->value)
            ->orderBy('c.id')
            ->select([
                'c.id as company_id', 'm.id as member_id', 'm.role', 'm.sees_all_orders', 'm.notify_on_orders', 'm.order_limit',
                'c.name', 'c.inn', 'c.kpp', 'c.ogrn', 'c.legal_address', 'c.customer_id', 'c.is_blocked', 'c.archived_at',
                'c.customer_group_id', 'c.price_list_id',
            ]);

        $managerColumns = ['manager.customer_group_id as manager_group_id', 'manager.is_blocked as manager_blocked', 'manager.anonymized_at as manager_anonymized_at'];

        if ($lock) {
            // The row of the main manager is never locked: the erasure of an account holds it while it takes companies.
            $rows = $query->sharedLock()->get();
            $managers = DB::table('customers as manager')->whereIn('manager.id', $rows->pluck('customer_id')->filter()->all())
                ->get(['manager.id', ...$managerColumns])->keyBy('id');

            foreach ($rows as $row) {
                $manager = $managers->get($row->customer_id);
                $row->manager_group_id = $manager?->manager_group_id;
                $row->manager_blocked = $manager?->manager_blocked;
                $row->manager_anonymized_at = $manager?->manager_anonymized_at;
            }
        } else {
            $rows = $query->leftJoin('customers as manager', 'manager.id', '=', 'c.customer_id')->addSelect($managerColumns)->get();
        }

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->company_id] = new Membership(
                (int) $row->company_id,
                (int) $row->member_id,
                CompanyRole::from((string) $row->role),
                (bool) $row->sees_all_orders,
                (bool) $row->notify_on_orders,
                $row->order_limit === null ? null : (string) $row->order_limit,
                (string) $row->name,
                (string) $row->inn,
                $row->kpp === null ? null : (string) $row->kpp,
                $row->ogrn === null ? null : (string) $row->ogrn,
                (string) $row->legal_address,
                $row->customer_id === null ? null : (int) $row->customer_id,
                (bool) $row->is_blocked,
                $row->archived_at !== null,
                $row->customer_group_id === null ? null : (int) $row->customer_group_id,
                $row->price_list_id === null ? null : (int) $row->price_list_id,
                $row->manager_group_id === null ? null : (int) $row->manager_group_id,
                (bool) $row->manager_blocked || $row->manager_anonymized_at !== null,
            );
        }

        return $result;
    }
}
