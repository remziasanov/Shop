<?php

declare(strict_types=1);

use App\Enums\CompanyMemberStatus;
use App\Enums\CompanyRole;
use App\Enums\ExportType;
use App\Enums\PriceChangeSource;
use App\Enums\PriceSource;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\CompanyMember;
use App\Models\CreditAccount;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\CustomerTag;
use App\Models\ExchangeRun;
use App\Models\ExchangeSource;
use App\Models\Order;
use App\Models\OrderTag;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\QuickOrderUpload;
use App\Models\Tag;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookStockMark;
use App\Services\Customers\CustomerCompanyService;
use App\Services\Customers\CustomerRetentionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates the 18 tables and the new columns of NF-179', function (): void {
    foreach (['webhook_endpoints', 'webhook_deliveries', 'webhook_stock_marks', 'api_tokens', 'api_requests', 'api_idempotency_keys', 'exchange_sources', 'exchange_runs',
        'tags', 'order_tag', 'customer_tag', 'automation_rules', 'automation_runs', 'price_lists', 'price_list_items', 'company_members', 'credit_accounts', 'quick_order_uploads'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }

    $columns = [
        'imports' => ['exchange_source_id'],
        'customers' => ['price_list_id', 'active_company_id', 'in_companies'],
        'customer_companies' => ['is_blocked', 'blocked_reason', 'customer_group_id', 'price_list_id', 'archived_at'],
        'carts' => ['customer_company_id'],
        'orders' => ['customer_company_id', 'credit_account_id', 'credit_term_days', 'payment_due_at', 'credit_reminded_at', 'credit_overdue_notified_at', 'exchange_exported_at'],
        'order_items' => ['price_list_id', 'price_list_name'],
        'price_history' => ['price_list_id', 'api_token_id'],
    ];

    foreach ($columns as $table => $names) {
        foreach ($names as $name) {
            expect(Schema::hasColumn($table, $name))->toBeTrue($table.'.'.$name);
        }
    }

    expect(Schema::hasIndex('orders', ['credit_account_id']))->toBeTrue()
        ->and(Schema::hasIndex('orders', ['customer_company_id', 'id']))->toBeTrue()
        ->and(Schema::hasIndex('customer_companies', ['customer_id']))->toBeTrue()
        ->and(Schema::hasIndex('webhook_deliveries', ['subject_type', 'subject_id']))->toBeTrue()
        ->and(Schema::hasIndex('customer_companies', ['customer_id'], 'unique'))->toBeFalse();
});

it('refuses the rollback of the stage before anything is dropped while a company has no customer (NF-179)', function (): void {
    CustomerCompany::factory()->create(['customer_id' => null]);

    expect(fn () => Artisan::call('migrate:rollback', ['--step' => migrationStepsFrom('2027_01_10_000001'), '--force' => true]))->toThrow(RuntimeException::class, 'Cannot roll back stage 36');

    expect(Schema::hasColumn('orders', 'customer_company_id'))->toBeTrue()
        ->and(Schema::hasTable('company_members'))->toBeTrue()
        ->and(Schema::hasTable('credit_accounts'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', 'like', '2027_01_10_%')->count())->toBe(17)
        ->and(DB::table('settings')->where('group', 'integrations')->where('name', 'exchange_orders_cursor')->exists())->toBeTrue()
        ->and(DB::table('settings')->where('group', 'general')->where('name', 'quick_order_storefront')->exists())->toBeTrue()
        ->and(DB::table('settings')->where('group', 'general')->where('name', 'credit_storefront')->exists())->toBeTrue()
        ->and(Schema::hasIndex('orders', ['type', 'updated_at', 'id']))->toBeTrue();

    // The newest migrations are rolled back first: a refused rollback must not delete their settings either.
    foreach (['integrations.exchange_orders_document_total', 'integrations.exchange_orders_api_cursor', 'integrations.exchange_orders_api_read_at', 'marketing.metrika_price_mode', 'sales.thanks_link_days', 'b2b.company_order_limit_manual'] as $setting) {
        [$group, $name] = explode('.', $setting);
        expect(DB::table('settings')->where('group', $group)->where('name', $name)->exists())->toBeTrue($setting);
    }
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');

it('has a working factory for every new model', function (string $model): void {
    $row = $model::factory()->create();

    expect($row->exists)->toBeTrue();
})->with([
    WebhookEndpoint::class, WebhookDelivery::class, WebhookStockMark::class, ApiToken::class, ApiRequest::class, ApiIdempotencyKey::class,
    ExchangeSource::class, ExchangeRun::class, Tag::class, OrderTag::class, CustomerTag::class, AutomationRule::class, AutomationRun::class,
    PriceList::class, PriceListItem::class, CompanyMember::class, CreditAccount::class, QuickOrderUpload::class,
]);

it('stores webhook addresses, secrets and source headers encrypted and hides them (NF-177)', function (): void {
    $endpoint = WebhookEndpoint::factory()->create(['url' => 'https://hooks.example.com/k/abc', 'secret' => 'whsec_plain']);
    $source = ExchangeSource::factory()->url()->create(['auth_header_name' => 'X-Api-Key', 'auth_header_value' => 'topsecret']);

    $raw = DB::table('webhook_endpoints')->where('id', $endpoint->id)->first();
    $rawSource = DB::table('exchange_sources')->where('id', $source->id)->first();

    expect($raw->url)->not->toContain('hooks.example.com')
        ->and($raw->secret)->not->toContain('whsec_plain')
        ->and($rawSource->auth_header_value)->not->toContain('topsecret')
        ->and($rawSource->url)->not->toContain('files.example.com')
        ->and($endpoint->fresh()->secret)->toBe('whsec_plain')
        ->and($endpoint->fresh()->toArray())->not->toHaveKeys(['url', 'secret', 'previous_secret'])
        ->and($source->fresh()->toArray())->not->toHaveKeys(['url', 'auth_header_value'])
        ->and((new WebhookEndpoint)->getFillable())->not->toContain('url', 'secret', 'previous_secret')
        ->and((new ApiToken)->getFillable())->not->toContain('token_hash')
        ->and((new CreditAccount)->getFillable())->not->toContain('credit_limit', 'term_days', 'is_active');
});

it('keeps one run per rule, subject and event key and one idempotency key per token', function (): void {
    $run = AutomationRun::factory()->create();
    $key = ApiIdempotencyKey::factory()->create();

    expect(fn () => AutomationRun::factory()->create($run->only(['automation_rule_id', 'subject_type', 'subject_id', 'event_key'])))->toThrow(QueryException::class)
        ->and(fn () => ApiIdempotencyKey::factory()->create($key->only(['api_token_id', 'key'])))->toThrow(QueryException::class);
});

it('maintains variant_key of price list rows and reads tags in their order', function (): void {
    $item = PriceListItem::factory()->create();
    $order = Order::factory()->create();
    $second = Tag::factory()->create(['position' => 2]);
    $first = Tag::factory()->create(['position' => 1]);
    OrderTag::factory()->create(['order_id' => $order->id, 'tag_id' => $second->id]);
    OrderTag::factory()->create(['order_id' => $order->id, 'tag_id' => $first->id]);

    expect($item->variant_key)->toBe(0)
        ->and($order->tags->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($first->orders->pluck('id')->all())->toBe([$order->id]);
});

it('makes the creator of a company its owner member (CO-02)', function (): void {
    $customer = Customer::factory()->create();
    $company = app(CustomerCompanyService::class)->save($customer, ['name' => 'ООО', 'inn' => '1234567894', 'kpp' => null, 'ogrn' => null, 'legal_address' => 'Адрес']);
    $member = $company->members()->sole();

    expect($member->customer_id)->toBe($customer->id)
        ->and($member->role)->toBe(CompanyRole::Owner)
        ->and($member->status)->toBe(CompanyMemberStatus::Active)
        ->and($customer->companyMemberships()->count())->toBe(1)
        ->and($customer->fresh()->in_companies)->toBeFalse();
});

it('keeps removing the company with its only account, though the database no longer cascades (NF-179)', function (): void {
    $customer = Customer::factory()->create(['email_verified_at' => null, 'created_at' => now()->subYears(2)]);
    CustomerCompany::factory()->create(['customer_id' => $customer->id]);
    $other = CustomerCompany::factory()->create();

    expect(app(CustomerRetentionService::class)->purgeUnverified())->toBe(1)
        ->and(CustomerCompany::query()->pluck('id')->all())->toBe([$other->id])
        ->and(CompanyMember::query()->where('customer_company_id', '!=', $other->id)->count())->toBe(0);

    $other->customer->delete();

    expect(CustomerCompany::query()->count())->toBe(0);
});

it('keeps an ownerless company when the row of the account is removed in the database', function (): void {
    $company = CustomerCompany::factory()->create();
    DB::table('customers')->where('id', $company->customer_id)->delete();

    expect($company->fresh()->customer_id)->toBeNull();
});

it('keeps price list and source references nullable when the parents go', function (): void {
    $list = PriceList::factory()->create();
    $customer = Customer::factory()->create();
    $customer->forceFill(['price_list_id' => $list->id])->save();
    PriceListItem::factory()->create(['price_list_id' => $list->id, 'product_id' => Product::factory()]);
    $list->delete();

    expect($customer->fresh()->price_list_id)->toBeNull()->and(PriceListItem::query()->count())->toBe(0);
});

it('does not offer the values no code writes yet in the admin filters (NF-173)', function (): void {
    expect(StockMovementReason::options())->not->toHaveKey('api')
        ->and(PriceChangeSource::options())->not->toHaveKey('api')
        ->and(StatusChangeSource::options())->not->toHaveKeys(['api', 'exchange', 'automation'])
        ->and(StockDocumentType::options())->not->toHaveKey('api')
        ->and(ExportType::OrdersCommerceMl->extension())->toBe('xml')
        ->and(PriceSource::Contract->label())->toBe('Цена по договору');

    foreach ([StockMovementReason::Api, PriceChangeSource::Api, StatusChangeSource::Api, StatusChangeSource::Exchange, StatusChangeSource::Automation, StockDocumentType::Api, ExportType::OrdersCommerceMl] as $case) {
        expect($case->label())->not->toContain('.');
    }
});
