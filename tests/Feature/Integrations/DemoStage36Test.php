<?php

declare(strict_types=1);

use App\Enums\TagKind;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\CompanyMember;
use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\ExchangeSource;
use App\Models\PriceList;
use App\Models\Tag;
use App\Models\WebhookEndpoint;
use App\Services\Demo\DemoCompanySeeder;
use App\Services\Demo\DemoContractSeeder;
use App\Settings\B2bSettings;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\Artisan;

/*
 * NF-182: everything shop:demo adds for stage 36, in one place; companies and the buyer in detail are in
 * B2b/Companies/DemoTest.
 */

it('adds exactly the demo of NF-182, switches nothing on and removes it with --fresh (D-234)', function (): void {
    Artisan::call('shop:demo', ['--no-images' => true]);
    Artisan::call('shop:demo', ['--no-images' => true]);

    $wholesale = Customer::query()->where('email', DemoContractSeeder::EMAIL)->sole();
    $list = PriceList::query()->sole();

    expect(Tag::query()->where('kind', TagKind::Order->value)->count())->toBe(3)
        ->and(Tag::query()->where('kind', TagKind::Customer->value)->count())->toBe(3)
        ->and(AutomationRule::query()->pluck('is_active')->all())->toBe([false, false])
        ->and($list->name)->toBe('Демо: договор')
        ->and($list->items()->count())->toBe(10)
        ->and($wholesale->price_list_id)->toBe($list->id)
        ->and(CustomerCompany::query()->where('customer_id', $wholesale->id)->count())->toBe(2)
        ->and(CompanyMember::query()->where('customer_id', Customer::query()->where('email', DemoCompanySeeder::BUYER_EMAIL)->value('id'))->count())->toBe(1)
        ->and(CreditAccount::query()->where('customer_id', $wholesale->id)->count())->toBe(1);

    // No secrets and no switch.
    expect(ApiToken::query()->count())->toBe(0)->and(WebhookEndpoint::query()->count())->toBe(0)->and(ExchangeSource::query()->count())->toBe(0);
    $integrations = app(IntegrationSettings::class)->toArray();
    $b2b = app(B2bSettings::class)->toArray();

    foreach (array_merge($integrations, $b2b) as $name => $value) {
        if (str_ends_with($name, '_enabled') || str_ends_with($name, '_seen')) {
            expect($value)->toBeFalse($name);
        }
    }

    Artisan::call('shop:demo', ['--fresh' => true, '--no-images' => true, '--limit' => 1]);

    expect(Tag::query()->count())->toBe(0)->and(AutomationRule::query()->count())->toBe(0)->and(PriceList::query()->count())->toBe(0)
        ->and(CustomerCompany::query()->count())->toBe(0)->and(CreditAccount::query()->count())->toBe(0)
        ->and(Customer::query()->whereIn('email', [DemoContractSeeder::EMAIL, DemoCompanySeeder::BUYER_EMAIL])->count())->toBe(0);
});
