<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\PriceList;
use App\Services\Customers\Companies\CompanyAccess;
use App\Settings\B2bSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CP-01, CP-03, CP-07: which contract price list, if any, applies to a buyer. The single place that decides it: while
 * the buyer acts for a company (CO-05) it is the list of the company, otherwise the personal one.
 *
 * A buyer without an assigned list costs nothing: neither a query nor a read of the settings (NF-176).
 */
final class ContractPrices
{
    public function enabled(): bool
    {
        return app(B2bSettings::class)->contract_prices_enabled;
    }

    /**
     * CP-03: the list of the company the buyer acts for, else the personal one. Null for a guest. A buyer without any
     * membership costs nothing here (NF-176).
     */
    public function priceListIdFor(?Customer $customer): ?int
    {
        if ($customer === null) {
            return null;
        }

        $acting = $customer->in_companies ? app(CompanyAccess::class)->acting($customer) : null;

        return $acting === null ? $customer->price_list_id : $acting->priceListId;
    }

    /**
     * The group as this buyer sees it: a copy carrying the buyer's price list, or the group itself when no list works.
     * Every price of the group instance then follows the list ({@see PriceResolver}); the group of anybody else, of the
     * feed and of the group price list never carries one.
     */
    public function apply(CustomerGroup $group, ?Customer $customer): CustomerGroup
    {
        $id = $this->priceListIdFor($customer);

        return $id === null ? $group : $this->applyList($group, $id);
    }

    /**
     * The personal list of the buyer, whatever they act for now: manual orders and the price explanation of staff.
     */
    public function applyPersonal(CustomerGroup $group, ?Customer $customer): CustomerGroup
    {
        $id = $customer?->price_list_id;

        return $id === null ? $group : $this->applyList($group, $id);
    }

    /**
     * For a request that exists (the order editor): the list of its company (`orders.customer_company_id`) while companies
     * are on, else the personal list of its buyer.
     */
    public function applyForOrder(CustomerGroup $group, ?int $customerId, ?int $companyId): CustomerGroup
    {
        if (! $this->enabled()) {
            return $group;
        }

        if ($companyId !== null && app(CompanyAccess::class)->enabled()) {
            $id = CustomerCompany::query()->whereKey($companyId)->value('price_list_id');

            return $id === null ? $group : $this->applyList($group, (int) $id);
        }

        return $customerId === null ? $group : $this->applyPersonal($group, Customer::query()->find($customerId));
    }

    private function applyList(CustomerGroup $group, int $priceListId): CustomerGroup
    {
        if (! $this->enabled()) {
            return $group;
        }

        $copy = clone $group;
        $copy->contractList = new ContractList($priceListId, app(B2bSettings::class)->contract_price_mode);

        return $copy;
    }

    /**
     * CP-07: the price list when it works today (active and inside its dates, in the shop's time zone), else null.
     */
    public function liveList(int $priceListId): ?PriceList
    {
        return $this->live(PriceList::query())->find($priceListId);
    }

    /**
     * The condition of a list that works today.
     *
     * @template T of Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function live(Builder|\Illuminate\Database\Query\Builder $query, string $table = 'price_lists'): Builder|\Illuminate\Database\Query\Builder
    {
        $today = self::today();

        return $query->where($table.'.is_active', true)
            ->where(fn ($inner) => $inner->whereNull($table.'.valid_from')->orWhereDate($table.'.valid_from', '<=', $today))
            ->where(fn ($inner) => $inner->whereNull($table.'.valid_until')->orWhereDate($table.'.valid_until', '>=', $today));
    }

    /** CP-07: today in the shop's time zone (`app.timezone`). */
    public static function today(): string
    {
        return now()->timezone((string) config('app.timezone'))->toDateString();
    }

    /**
     * CP-05: what the key of a shared fragment cache must add for this viewer: empty without a working list, otherwise
     * the list, its version and the mode. One query for a viewer with a list, none otherwise.
     */
    public function cacheSuffix(CustomerGroup $group): string
    {
        $list = $group->contractList;

        if ($list === null) {
            return '';
        }

        $version = $this->live(DB::table('price_lists')->where('price_lists.id', $list->id))->value('version');

        return $version === null ? '' : ':cp'.$list->id.'-'.(int) $version.'-'.$list->mode->value;
    }
}
