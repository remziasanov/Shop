<?php

declare(strict_types=1);

use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Resources\Automation\AutomationRules\AutomationRuleResource;
use App\Filament\Resources\Automation\AutomationRuns\AutomationRunResource;
use App\Filament\Resources\Exchange\ExchangeRuns\ExchangeRunResource;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Webhooks\WebhookDeliveries\WebhookDeliveryResource;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\ExchangeSource;
use App\Models\PriceList;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Livewire\Livewire;

beforeEach(function (): void {
    automationOn(['api_enabled' => true, 'api_seen' => true, 'webhooks_enabled' => true, 'webhooks_seen' => true, 'exchange_enabled' => true, 'exchange_import_enabled' => true, 'exchange_seen' => true]);
    contractsOn();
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

it('names an empty journal without repeating the plural label', function (): void {
    $this->get(ExchangeRunResource::getUrl('index'))->assertOk()->assertDontSee('Не найдено Журнал обмена')->assertSee(__('integrations.exchange.runs_empty'));
});

it('heads the windows of tags with their own phrases', function (): void {
    $page = Livewire::test(ManageTags::class)->mountAction('create');

    expect((string) $page->instance()->getMountedAction()?->getModalHeading())->toBe('Новая метка');
});

it('keeps the many filters of the order list in two columns with their own scroll (OR-01)', function (): void {
    $table = Livewire::test(ListOrders::class)->instance()->getTable();

    expect($table->getFiltersFormMaxHeight())->toBe('70vh')->and($table->getFiltersFormColumns())->toBe(['default' => 1, 'sm' => 2]);
});
