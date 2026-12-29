<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Services\Demo\DemoCompanySeeder;
use App\Services\Demo\DemoContractSeeder;
use App\Settings\B2bSettings;
use Illuminate\Support\Facades\Artisan;

it('adds two companies with a buyer, switches nothing on and removes them with --fresh (NF-182)', function (): void {
    Artisan::call('shop:demo', ['--no-images' => true]);
    Artisan::call('shop:demo', ['--no-images' => true]);
    $owner = Customer::query()->where('email', DemoContractSeeder::EMAIL)->sole();
    $buyer = Customer::query()->where('email', DemoCompanySeeder::BUYER_EMAIL)->sole();
    $second = CustomerCompany::query()->where('name', DemoCompanySeeder::SECOND_NAME)->sole();

    expect(CustomerCompany::query()->where('customer_id', $owner->id)->count())->toBe(2)
        ->and(CompanyMember::query()->where('customer_company_id', $second->id)->where('customer_id', $buyer->id)->sole()->role)->toBe(CompanyRole::Buyer)
        ->and($owner->in_companies)->toBeTrue()->and($buyer->in_companies)->toBeTrue()
        ->and(app(B2bSettings::class)->companies_enabled)->toBeFalse()
        ->and(app(B2bSettings::class)->companies_seen)->toBeFalse();

    Artisan::call('shop:demo', ['--fresh' => true, '--no-images' => true, '--limit' => 1]);

    // With `--limit` nothing of this is seeded again.
    expect(CustomerCompany::query()->count())->toBe(0)->and(CompanyMember::query()->count())->toBe(0)
        ->and(Customer::query()->whereIn('email', [DemoContractSeeder::EMAIL, DemoCompanySeeder::BUYER_EMAIL])->count())->toBe(0);
});
