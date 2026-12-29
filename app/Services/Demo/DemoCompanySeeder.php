<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Services\Customers\Companies\CompanyAccess;
use Illuminate\Support\Str;
use Throwable;

/**
 * NF-182: something to look at once companies are switched on: the demo wholesale customer of {@see DemoContractSeeder}
 * gets two companies, and the second one has a buyer with an order limit. No switch is turned on. The companies are
 * recognised by their owner and name, the buyer by the demo address, so `--fresh` removes only them.
 *
 * The deferred payment account of NF-182 belongs to stage 36, part 5c: it is added for the second company.
 */
final class DemoCompanySeeder
{
    public const BUYER_EMAIL = 'demo-company-buyer@example.test';

    public const FIRST_NAME = 'ООО «Демо-Ромашка»';

    public const SECOND_NAME = 'ИП Демо Сергей Пример';

    private const ORDER_LIMIT = '100000.00';

    public function __construct(private readonly CompanyAccess $access) {}

    public function run(): void
    {
        $owner = Customer::query()->where('email', DemoContractSeeder::EMAIL)->first();

        if ($owner === null) {
            return;
        }

        $this->company($owner, self::FIRST_NAME, '7700000009', '770001001');
        $second = $this->company($owner, self::SECOND_NAME, '770000000082', null);

        $buyer = Customer::query()->where('email', self::BUYER_EMAIL)->first();

        if ($buyer === null) {
            $buyer = new Customer;
            $buyer->forceFill([
                'name' => __('b2b.companies.demo_buyer'),
                'email' => self::BUYER_EMAIL,
                'password' => Str::random(40),
                'email_verified_at' => now(),
                'consent_at' => now(),
                'customer_group_id' => CustomerGroup::retail()->id,
            ])->save();
        }

        CompanyMember::query()->firstOrCreate(
            ['customer_company_id' => $second->id, 'customer_id' => $buyer->id],
            ['role' => CompanyRole::Buyer, 'status' => CompanyMemberStatus::Active, 'order_limit' => self::ORDER_LIMIT, 'joined_at' => now()],
        );

        $this->access->refresh([$owner->id, $buyer->id]);
    }

    /** Call before {@see DemoContractSeeder::fresh()}: it removes the owner. A company with requests stays. */
    public function fresh(): void
    {
        $owner = Customer::query()->where('email', DemoContractSeeder::EMAIL)->first();

        if ($owner !== null) {
            $companies = CustomerCompany::query()->where('customer_id', $owner->id)->whereIn('name', [self::FIRST_NAME, self::SECOND_NAME])->get();

            foreach ($companies as $company) {
                if (! Order::withTrashed()->where('customer_company_id', $company->id)->exists()) {
                    $company->delete();
                }
            }

            $this->access->refresh([$owner->id]);
        }

        try {
            Customer::query()->where('email', self::BUYER_EMAIL)->first()?->delete();
        } catch (Throwable) {
            // Requests of the demo buyer stay with them.
        }
    }

    private function company(Customer $owner, string $name, string $inn, ?string $kpp): CustomerCompany
    {
        $company = CustomerCompany::query()->where('customer_id', $owner->id)->where('name', $name)->first();

        if ($company === null) {
            $company = new CustomerCompany;
            $company->fill(['name' => $name, 'inn' => $inn, 'kpp' => $kpp, 'legal_address' => '101000, г. Москва, ул. Демонстрационная, 1']);
            $company->customer_id = $owner->id;
            $company->save();
        }

        return $company;
    }
}
