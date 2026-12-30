<?php

declare(strict_types=1);

use App\Filament\Resources\Api\ApiRequests\ApiRequestResource;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Companies\RelationManagers\OrdersRelationManager;
use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\PriceLists\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Webhooks\WebhookDeliveries\WebhookDeliveryResource;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\CompanyMember;
use App\Models\CustomerCompany;
use App\Models\ExchangeSource;
use App\Models\PriceList;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Livewire\Livewire;

beforeEach(function (): void {
    automationOn(['api_enabled' => true, 'api_seen' => true, 'webhooks_enabled' => true, 'webhooks_seen' => true, 'exchange_enabled' => true, 'exchange_import_enabled' => true, 'exchange_seen' => true]);
    contractsOn();
    companiesOn();
    $this->actingAs(User::factory()->admin()->create());
});

/** The text of the page heading. */
function adminHeading(string $url): string
{
    $html = (string) test()->get($url)->assertOk()->getContent();
    preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $html, $heading);

    return trim(html_entity_decode(strip_tags($heading[1] ?? ''), ENT_QUOTES | ENT_HTML5));
}

it('heads the create and edit pages of stage 36 with Russian phrases', function (): void {
    $list = PriceList::factory()->create(['name' => 'Договор']);
    $pages = [
        [AutomationRuleResource::class, AutomationRule::factory()->create(), 'Новое правило', 'Редактирование правила'],
        [WebhookEndpointResource::class, WebhookEndpoint::factory()->create(), 'Новый адрес вебхуков', 'Редактирование адреса вебхуков'],
        [ExchangeSourceResource::class, ExchangeSource::factory()->create(), 'Новый источник обмена', 'Редактирование источника обмена'],
        [ApiTokenResource::class, ApiToken::factory()->create(), 'Новый токен', 'Редактирование токена'],
        [PriceListResource::class, $list, 'Новый прайс-лист', 'Редактирование прайс-листа «Договор»'],
    ];

    foreach ($pages as [$resource, $record, $create, $edit]) {
        expect(adminHeading($resource::getUrl('create')))->toBe($create, $resource)
            ->and(adminHeading($resource::getUrl('edit', ['record' => $record])))->toBe($edit, $resource);
    }
});

it('writes the list headings in sentence case', function (): void {
    foreach ([
        AutomationRunResource::class => 'Журнал правил',
        WebhookDeliveryResource::class => 'Журнал вебхуков',
        ExchangeRunResource::class => 'Журнал обмена',
        PriceListResource::class => 'Прайс-листы по договору',
    ] as $resource => $heading) {
        expect(adminHeading($resource::getUrl('index')))->toBe($heading, $resource);
    }
});

it('names every empty list and journal with its own phrase', function (): void {
    foreach ([
        AutomationRuleResource::class => 'automation.rules.empty_list',
        AutomationRunResource::class => 'automation.rules.runs_empty',
        WebhookEndpointResource::class => 'integrations.webhooks.empty_list',
        WebhookDeliveryResource::class => 'integrations.webhooks.journal_empty',
        ExchangeSourceResource::class => 'integrations.exchange.empty_list',
        ExchangeRunResource::class => 'integrations.exchange.runs_empty',
        ApiTokenResource::class => 'integrations.api.empty_list',
        ApiRequestResource::class => 'integrations.api.journal_empty',
        PriceListResource::class => 'b2b.price_lists.empty_list',
        TagResource::class => 'automation.tags.empty_list',
        CompanyResource::class => 'b2b.companies.admin.empty_list',
    ] as $resource => $key) {
        expect(__($key))->not->toBe($key);
        $this->get($resource::getUrl('index'))->assertOk()->assertSee(__($key))->assertDontSee('Не найдено ');
    }
});

it('names the empty tables of a price list and of a company', function (): void {
    $list = PriceList::factory()->create();
    $company = CustomerCompany::factory()->create();
    // The owner is a member from the start: the list of members is emptied to see its phrase.
    CompanyMember::query()->where('customer_company_id', $company->id)->delete();

    foreach ([
        [ItemsRelationManager::class, $list, EditPriceList::class, 'b2b.price_lists.rows_empty'],
        [MembersRelationManager::class, $company, ViewCompany::class, 'b2b.companies.admin.members_empty'],
        [OrdersRelationManager::class, $company, ViewCompany::class, 'b2b.companies.admin.orders_empty'],
    ] as [$manager, $owner, $page, $key]) {
        Livewire::test($manager, ['ownerRecord' => $owner, 'pageClass' => $page])->assertSee(__($key));
    }
});

it('heads the windows of tags with their own phrases', function (): void {
    $page = Livewire::test(ManageTags::class)->mountAction('create');

    expect((string) $page->instance()->getMountedAction()?->getModalHeading())->toBe('Новая метка');
});

it('keeps the many filters of the order list in two columns with their own scroll (OR-01)', function (): void {
    $table = Livewire::test(ListOrders::class)->instance()->getTable();

    expect($table->getFiltersFormMaxHeight())->toBe('70vh')->and($table->getFiltersFormColumns())->toBe(['default' => 1, 'sm' => 2]);
});
