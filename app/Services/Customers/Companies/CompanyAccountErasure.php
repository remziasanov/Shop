<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\Customers\EmailNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * CO-10: what happens to companies when an account is deleted or anonymized. A company with another active manager
 * stays (the earliest one becomes the main manager); without one it is deleted when it has no orders, otherwise it is
 * archived with anonymized requisites and nobody else keeps access.
 */
final class CompanyAccountErasure
{
    public function __construct(private readonly CompanyAccess $access, private readonly CompanyGuard $guard) {}

    /**
     * Companies the erasure of the account would close: the customer is the only manager and somebody else is in them
     * or they have orders.
     *
     * @return list<CustomerCompany>
     */
    public function closing(int $customerId): array
    {
        $result = [];

        foreach ($this->companiesOf($customerId) as $company) {
            if ($this->hasOtherOwner($company->id, $customerId)) {
                continue;
            }

            $owner = $company->customer_id === $customerId || CompanyMember::query()->where('customer_company_id', $company->id)
                ->where('customer_id', $customerId)->where('role', CompanyRole::Owner->value)->exists();

            if ($owner && (Order::withTrashed()->where('customer_company_id', $company->id)->exists()
                || CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', '!=', $customerId)->exists())) {
                $result[] = $company;
            }
        }

        return $result;
    }

    /**
     * Call inside the transaction of the deletion.
     *
     * @return list<int> companies that stay: the payer requisites of their orders are not wiped
     */
    public function erase(int $customerId, ?string $email = null): array
    {
        $surviving = [];
        $touched = [];

        foreach ($this->companiesOf($customerId) as $company) {
            $company = CustomerCompany::query()->whereKey($company->id)->lockForUpdate()->first();

            if ($company === null) {
                continue;
            }

            $member = CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', $customerId)->first();
            $manages = $company->customer_id === $customerId || $member?->role === CompanyRole::Owner;
            $member?->delete();
            $others = CompanyMember::query()->where('customer_company_id', $company->id)->whereNotNull('customer_id')->pluck('customer_id')->map(intval(...))->all();
            $touched = [...$touched, ...$others];

            if (! $manages || $this->hasOtherOwner($company->id, $customerId)) {
                if ($company->customer_id === $customerId) {
                    $company->forceFill(['customer_id' => null])->save();
                }

                $this->guard->syncPrimaryManager($company);
                $surviving[] = $company->id;
            } elseif (Order::withTrashed()->where('customer_company_id', $company->id)->exists()) {
                $this->close($company);
            } else {
                $company->delete();
            }
        }

        // Unanswered invitations sent by the account and to its address; the address is compared in PHP, as the
        // collation of MySQL ignores accents (D-392).
        CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)->where('invited_by_customer_id', $customerId)->delete();
        $address = EmailNormalizer::normalize($email);

        if ($address !== null) {
            CompanyMember::query()->where('status', CompanyMemberStatus::Invited->value)->where('invited_email', $address)->get()
                ->filter(fn (CompanyMember $member): bool => $member->invited_email === $address)
                ->each(fn (CompanyMember $member) => $member->delete());
        }

        DB::table('customers')->where('id', $customerId)->update(['in_companies' => false, 'active_company_id' => null]);
        $this->access->refresh($touched);
        $this->access->flush();

        return $surviving;
    }

    /**
     * The bulk deletion of accounts that were never confirmed (CA-12, CA-17): only the accounts with a company or a
     * membership are handled one by one.
     *
     * @param  list<int>  $customerIds
     */
    public function eraseMany(array $customerIds): void
    {
        if ($customerIds === []) {
            return;
        }

        $ids = CustomerCompany::query()->whereIn('customer_id', $customerIds)->pluck('customer_id')
            ->merge(CompanyMember::query()->whereIn('customer_id', $customerIds)->pluck('customer_id'))
            ->map(intval(...))->unique();

        foreach ($ids as $id) {
            $this->erase($id);
        }
    }

    /**
     * CO-10: requisites of an individual entrepreneur are personal data.
     */
    private function close(CustomerCompany $company): void
    {
        CompanyMember::query()->where('customer_company_id', $company->id)->delete();
        // NF-178: the orders keep their debt, the terms stop.
        CreditAccounts::deactivate('customer_company_id', $company->id);
        $company->forceFill([
            'customer_id' => null,
            'name' => __('b2b.companies.deleted_name'),
            'inn' => '',
            'kpp' => null,
            'ogrn' => null,
            'legal_address' => '',
            'archived_at' => $company->archived_at ?? now(),
            'blocked_reason' => null,
            'price_list_id' => null,
            'customer_group_id' => null,
        ])->save();
    }

    /**
     * @return iterable<CustomerCompany>
     */
    private function companiesOf(int $customerId): iterable
    {
        return CustomerCompany::query()->where('customer_id', $customerId)
            ->orWhereIn('id', CompanyMember::query()->select('customer_company_id')->where('customer_id', $customerId))
            ->orderBy('id')->get();
    }

    private function hasOtherOwner(int $companyId, int $customerId): bool
    {
        return CompanyMember::query()->where('customer_company_id', $companyId)->where('customer_id', '!=', $customerId)
            ->where('role', CompanyRole::Owner->value)->where('status', CompanyMemberStatus::Active->value)->exists();
    }
}
