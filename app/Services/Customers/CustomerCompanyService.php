<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use App\Settings\B2bSettings;
use Illuminate\Support\Facades\DB;

/**
 * Company requisites of a customer (CA-10) while several companies are switched off: the first company the customer is
 * the main manager of. The others, if any were made before the switch-off, stay stored (CO-01). The values are
 * validated by the form request (INN, KPP, OGRN rules); this service stores them.
 */
final class CustomerCompanyService
{
    public function find(Customer $customer): ?CustomerCompany
    {
        return CustomerCompany::query()->where('customer_id', $customer->id)->whereNull('archived_at')->orderBy('id')->first();
    }

    /**
     * One company per customer is kept by the lock of the customer row: the column has no unique index (stage 36), so
     * a second writer must wait here and then find the row.
     *
     * @param  array{name: string, inn: string, kpp?: string|null, ogrn?: string|null, legal_address: string}  $data
     */
    public function save(Customer $customer, array $data): CustomerCompany
    {
        return DB::transaction(function () use ($customer, $data): CustomerCompany {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();

            $company = $this->find($customer) ?? new CustomerCompany;
            $company->fill([
                'name' => trim($data['name']),
                'inn' => $data['inn'],
                'kpp' => $this->blankToNull($data['kpp'] ?? null),
                'ogrn' => $this->blankToNull($data['ogrn'] ?? null),
                'legal_address' => trim($data['legal_address']),
            ]);
            $company->customer_id = $customer->id;
            $company->save();
            $this->refreshFlags($company->id);

            return $company;
        });
    }

    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer): void {
            $company = $this->find($customer);

            if ($company === null) {
                return;
            }

            // CO-03: a company with orders or with other members is archived, so that nothing of theirs is lost.
            if (Order::withTrashed()->where('customer_company_id', $company->id)->exists()
                || CompanyMember::query()->where('customer_company_id', $company->id)->where('customer_id', '!=', $customer->id)->exists()) {
                $company->forceFill(['archived_at' => now()])->save();
                $this->refreshFlags($company->id);

                return;
            }

            $company->delete();
        });
    }

    /** Keeps `customers.in_companies` right for a shop that had several companies on before (NF-176). */
    private function refreshFlags(int $companyId): void
    {
        if (app(B2bSettings::class)->companies_seen) {
            app(CompanyAccess::class)->refreshCompany($companyId);
        }
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
