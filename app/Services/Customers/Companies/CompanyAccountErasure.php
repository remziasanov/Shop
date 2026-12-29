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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CO-10: what happens to companies when an account is deleted or anonymized. A company with another active manager
 * stays (the earliest one becomes the main manager); without one it is deleted when it has no orders, otherwise it is
 * archived with anonymized requisites, in its orders too, and nobody else keeps access.
 */
final class CompanyAccountErasure
{
    private const CHUNK = 500;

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
     * Runs in its own transaction (a savepoint inside the one of the deletion): the company locks hold and a failure
     * leaves no company without a manager, also for the callers that have no transaction (CA-12, a plain delete).
     *
     * @return list<int> companies that stay: the payer requisites of their orders are not wiped
     */
    public function erase(int $customerId, ?string $email = null): array
    {
        return DB::transaction(fn (): array => $this->eraseLocked($customerId, $email));
    }

    /**
     * @return list<int>
     */
    private function eraseLocked(int $customerId, ?string $email): array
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
        $blank = [
            'name' => __('b2b.companies.deleted_name'),
            'inn' => '',
            'kpp' => null,
            'ogrn' => null,
            'legal_address' => '',
        ];
        $company->forceFill([
            ...$blank,
            'customer_id' => null,
            'archived_at' => $company->archived_at ?? now(),
            'blocked_reason' => null,
            'price_list_id' => null,
            'customer_group_id' => null,
        ])->save();
        $this->anonymizePayers($company->id, $blank);
    }

    /**
     * CO-10: the orders of a closed company, the ones other members placed too, keep their totals but not the
     * requisites: the company part of the payer snapshot becomes the anonymized one.
     *
     * @param  array{name: string, inn: string, kpp: null, ogrn: null, legal_address: string}  $blank
     */
    private function anonymizePayers(int $companyId, array $blank): void
    {
        Order::withTrashed()->where('customer_company_id', $companyId)->whereNotNull('payer_snapshot')
            ->select(['id', 'payer_snapshot'])
            ->chunkById(self::CHUNK, function (Collection $orders) use ($blank): void {
                $byValue = [];

                foreach ($orders as $order) {
                    $snapshot = $order->payer_snapshot;

                    if (is_array($snapshot) && is_array($snapshot['company'] ?? null)) {
                        $value = json_encode([...$snapshot, 'company' => $blank], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                        $byValue[$value][] = $order->id;
                    }
                }

                foreach ($byValue as $value => $ids) {
                    Order::withTrashed()->whereKey($ids)->update(['payer_snapshot' => $value]);
                }
            });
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
