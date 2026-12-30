<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Jobs\AnonymizeCompanyPayers;
use App\Models\Cart;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Services\B2b\Credit\CreditAccounts;
use App\Services\Customers\EmailNormalizer;
use App\Settings\B2bSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CO-10: what happens to companies when an account is deleted or anonymized. A company with another active manager
 * stays (the earliest one becomes the main manager); without one it is deleted when it has no orders, otherwise it is
 * archived with anonymized requisites, in its orders too, and nobody else keeps access.
 */
final class CompanyAccountErasure
{
    private const ATTEMPTS = 3;

    private const REQUEUE_CHUNK = 100;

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
        // Retried on a deadlock when this is the outer transaction; inside another one the outer unit retries.
        return DB::transaction(fn (): array => $this->eraseLocked($customerId, $email), self::ATTEMPTS);
    }

    /**
     * NF-175, CO-10: the step of `shop:cleanup` that queues again the anonymization of the payer snapshots of closed
     * companies, should its job have failed for good or been lost. A closed company has no manager, is archived and has
     * the blank requisites. No query while companies were never switched on.
     *
     * @return int companies whose job was queued
     */
    public function requeuePayerAnonymization(float $deadline): int
    {
        if (! app(B2bSettings::class)->companies_seen) {
            return 0;
        }

        $blank = self::blankRequisites();
        $queued = 0;
        $lastId = 0;

        do {
            $ids = DB::table('customer_companies as c')->whereNull('c.customer_id')->whereNotNull('c.archived_at')
                ->where('c.inn', $blank['inn'])->where('c.name', $blank['name'])->where('c.id', '>', $lastId)
                // Any requisite that differs from the blank one, as the job compares.
                ->whereExists(fn (Builder $orders) => $orders->from('orders')->whereColumn('orders.customer_company_id', 'c.id')
                    ->whereNotNull('orders.payer_snapshot')
                    ->where(fn (Builder $payer) => $payer->where('orders.payer_snapshot->company->name', '!=', $blank['name'])
                        ->orWhere('orders.payer_snapshot->company->inn', '!=', $blank['inn'])
                        ->orWhere('orders.payer_snapshot->company->legal_address', '!=', $blank['legal_address'])
                        ->orWhereNotNull('orders.payer_snapshot->company->kpp')
                        ->orWhereNotNull('orders.payer_snapshot->company->ogrn')))
                ->orderBy('c.id')->limit(self::REQUEUE_CHUNK)->pluck('c.id');

            foreach ($ids as $id) {
                $lastId = (int) $id;
                AnonymizeCompanyPayers::dispatch($lastId);
                $queued++;
            }
        } while ($ids->count() === self::REQUEUE_CHUNK && microtime(true) < $deadline);

        return $queued;
    }

    /**
     * The carts a removal of these accounts reaches through the database: their own and the ones collected for their
     * companies. Read outside the transaction that locks them.
     *
     * @param  list<int>  $customerIds
     * @return list<int>
     */
    public function cartIds(array $customerIds): array
    {
        $companies = CustomerCompany::query()->whereIn('customer_id', $customerIds)->pluck('id')
            ->merge(CompanyMember::query()->whereIn('customer_id', $customerIds)->pluck('customer_company_id'))
            ->unique()->all();

        return array_values(Cart::query()->whereIn('customer_id', $customerIds)->orWhereIn('customer_company_id', $companies)
            ->pluck('id')->map(intval(...))->all());
    }

    /**
     * NF-180: carts come before companies, as at a checkout. The first lock of the transaction.
     *
     * @param  list<int>  $cartIds
     */
    public function lockCarts(array $cartIds): void
    {
        if ($cartIds !== []) {
            Cart::query()->whereKey($cartIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * The ids of the companies an erasure would touch. Read before the transaction that locks them: a plain read inside
     * it would fix the snapshot before the locks are held.
     *
     * @return list<int>
     */
    public function companyIds(int $customerId): array
    {
        return array_values(array_map(fn (CustomerCompany $company): int => $company->id, [...$this->companiesOf($customerId)]));
    }

    /**
     * Locks the companies before the customer row: every change of a company locks the company first and then the
     * customers of its members. Call inside a transaction.
     *
     * @param  list<int>  $companyIds
     */
    public function lockCompanies(array $companyIds): void
    {
        if ($companyIds !== []) {
            CustomerCompany::query()->whereKey($companyIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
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
        $company->forceFill([
            ...self::blankRequisites(),
            'customer_id' => null,
            'archived_at' => $company->archived_at ?? now(),
            'blocked_reason' => null,
            'price_list_id' => null,
            'customer_group_id' => null,
        ])->save();
        // The orders are anonymized by a job in small steps, so their rows are not all locked until this commits. With the
        // database queue the job is written in this transaction, so it cannot get lost.
        AnonymizeCompanyPayers::dispatch($company->id);
    }

    /**
     * What is left of the requisites of a closed company, on the company and in the payer snapshots.
     *
     * @return array{name: string, inn: string, kpp: null, ogrn: null, legal_address: string}
     */
    public static function blankRequisites(): array
    {
        return ['name' => __('b2b.companies.deleted_name'), 'inn' => '', 'kpp' => null, 'ogrn' => null, 'legal_address' => ''];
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
