<?php

declare(strict_types=1);

namespace App\Services\Customers\Companies;

use App\Exceptions\CompanyException;
use App\Models\Cart;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * CO-03: the companies of a customer in the cabinet. The requisites are validated by the form request.
 */
final class CompanyService
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly CompanyAccess $access, private readonly CompanyGuard $guard) {}

    /**
     * @param  array{name: string, inn: string, kpp?: string|null, ogrn?: string|null, legal_address: string}  $data
     *
     * @throws CompanyException
     */
    public function create(Customer $customer, array $data): CustomerCompany
    {
        return DB::transaction(function () use ($customer, $data): CustomerCompany {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $this->guard->assertRoomForCompany($customer->id);

            $company = new CustomerCompany;
            $company->fill($this->attributes($data));
            $company->customer_id = $customer->id;
            $company->save();
            $this->access->refresh([$customer->id]);

            return $company;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array{name: string, inn: string, kpp?: string|null, ogrn?: string|null, legal_address: string}  $data
     *
     * @throws CompanyException
     */
    public function update(Customer $actor, int $companyId, array $data): void
    {
        DB::transaction(function () use ($actor, $companyId, $data): void {
            $company = $this->guard->lockManaged($actor, $companyId);
            $company->fill($this->attributes($data))->save();
            $this->access->flush();
        }, self::ATTEMPTS);
    }

    /** CO-03: hidden from the choice; orders and documents stay. */
    public function setArchived(Customer $actor, int $companyId, bool $archived): void
    {
        DB::transaction(function () use ($actor, $companyId, $archived): void {
            $company = $this->guard->lockManaged($actor, $companyId);

            if (! $archived && $company->archived_at !== null) {
                $this->guard->assertRoomForCompany($actor->id);
            }

            $company->forceFill(['archived_at' => $archived ? ($company->archived_at ?? now()) : null])->save();
            $this->access->refreshCompany($company->id);
        }, self::ATTEMPTS);
    }

    /** CO-03: a company with orders is archived, never deleted. */
    public function delete(Customer $actor, int $companyId): void
    {
        // Deleting empties the reference in the carts collected for the company; they are locked first, as at a checkout.
        $cartIds = Cart::query()->where('customer_company_id', $companyId)->pluck('id')->all();

        DB::transaction(function () use ($actor, $companyId, $cartIds): void {
            if ($cartIds !== []) {
                Cart::query()->whereKey($cartIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }

            $company = $this->guard->lockManaged($actor, $companyId);

            if (Order::withTrashed()->where('customer_company_id', $company->id)->exists()) {
                throw new CompanyException(__('b2b.companies.errors.has_orders'));
            }

            $members = CompanyMember::query()->where('customer_company_id', $company->id)->pluck('customer_id')->all();
            $company->delete();
            $this->access->refresh(array_map(fn ($id): ?int => $id === null ? null : (int) $id, $members));
        }, self::ATTEMPTS);
    }

    /**
     * @param  array{name: string, inn: string, kpp?: string|null, ogrn?: string|null, legal_address: string}  $data
     * @return array{name: string, inn: string, kpp: string|null, ogrn: string|null, legal_address: string}
     */
    private function attributes(array $data): array
    {
        $blank = fn (?string $value): ?string => trim((string) $value) === '' ? null : trim((string) $value);

        return [
            'name' => trim($data['name']),
            'inn' => $data['inn'],
            'kpp' => $blank($data['kpp'] ?? null),
            'ogrn' => $blank($data['ogrn'] ?? null),
            'legal_address' => trim($data['legal_address']),
        ];
    }

    /** Whether the company may still be deleted from the cabinet. */
    public function deletable(CustomerCompany $company): bool
    {
        return ! Order::withTrashed()->where('customer_company_id', $company->id)->exists();
    }
}
