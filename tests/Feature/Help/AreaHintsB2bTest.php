<?php

declare(strict_types=1);

use App\Enums\AutomationAction;
use App\Enums\AutomationTrigger;
use App\Enums\WholesaleApplicationStatus;
use App\Filament\Resources\Api\ApiTokens\Pages\CreateApiToken;
use App\Filament\Resources\Automation\AutomationRules\Pages\CreateAutomationRule;
use App\Filament\Resources\Automation\AutomationRules\Pages\ListAutomationRules;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\CustomerSegments\Pages\CreateCustomerSegment;
use App\Filament\Resources\DiscountRules\Pages\CreateDiscountRule;
use App\Filament\Resources\DiscountRules\Pages\ListDiscountRules;
use App\Filament\Resources\Exchange\ExchangeSources\Pages\CreateExchangeSource;
use App\Filament\Resources\PriceLists\Pages\CreatePriceList;
use App\Filament\Resources\PriceLists\Pages\EditPriceList;
use App\Filament\Resources\PriceLists\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\CreateWebhookEndpoint;
use App\Filament\Resources\WholesaleApplications\Pages\ViewWholesaleApplication;
use App\Models\Customer;
use App\Models\User;
use App\Models\WholesaleApplication;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Integrations\Api\ApiTokens;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * HN-17 / NF-191: the fields of B2B, integrations, auto-discounts and segments whose effect is not obvious from the
 * label keep a hint. Every field must render its own text, so a removed or swapped hint fails. This list is the
 * «перечень полей» of HN-17 for these areas (D-439).
 */

beforeEach(function (): void {
    companiesOn();
    contractsOn();
    creditOn();
    apiOn();
    webhooksOn();
    exchangeOn();
    automationOn();
    discountsOn();
    togetherOn();
    marketingSettings(['segments_enabled' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->owner = makeCustomer();
    $this->company = companyOf($this->owner);
});

/**
 * @param  array<int|string, mixed>  $components
 * @param  array<string, list<string|null>>  $fields  name => the helper text of every component with this name
 */
function areaHintWalk(array $components, array &$fields): void
{
    foreach ($components as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        if ($component instanceof Field) {
            $hint = null;

            foreach ($component->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents(withHidden: true) ?? [] as $content) {
                if ($content instanceof Text && filled($content->getContent())) {
                    $hint = (string) $content->getContent();
                }
            }

            $fields[$component->getName()][] = $hint;
        }

        // A repeater is walked from its definition, so that a field is found with no rows at all.
        if ($component instanceof Repeater || $component instanceof Builder) {
            $row = Schema::make($component->getLivewire())->parentComponent($component)->components($component->getDefaultChildComponents());
            areaHintWalk($row->getComponents(withActions: false, withHidden: true), $fields);

            continue;
        }

        foreach ($component->getChildSchemas(withHidden: true) as $key => $schema) {
            if ($key !== Field::BELOW_CONTENT_SCHEMA_KEY) {
                areaHintWalk($schema->getComponents(withActions: false, withHidden: true), $fields);
            }
        }
    }
}

/**
 * Every listed field is in the form and each of its components renders one of the texts named for it.
 *
 * @param  array<string, string|list<string>>  $expected  field => hint key, or the keys its state chooses from
 */
function expectHints(Testable $page, array $expected, bool $action = false): void
{
    $livewire = $page->instance();
    $schema = $livewire->getSchema($action ? $livewire->getMountedActionSchemaName() : 'form');
    expect($schema)->not->toBeNull();

    $fields = [];
    areaHintWalk($schema->getComponents(withActions: false, withHidden: true), $fields);
    $replace = ['max' => DiscountRuleSaver::MAX_COMPANIONS, 'limit' => ApiTokens::MAX_IPS];

    foreach ($expected as $field => $keys) {
        expect($fields)->toHaveKey($field);
        $texts = array_map(fn (string $key): string => __($key, $replace), (array) $keys);

        foreach ($fields[$field] as $rendered) {
            expect($texts)->toContain($rendered);
        }
    }
}

it('keeps the hints of the price lists (HN-17)', function (): void {
    $list = contractList(customer: $this->owner);

    expectHints(Livewire::test(CreatePriceList::class), ['code' => 'b2b.price_lists.hints.code', 'valid_from' => 'b2b.price_lists.hints.valid_from', 'valid_until' => 'b2b.price_lists.hints.valid_until', 'is_active' => 'b2b.price_lists.hints.is_active']);
    expectHints(
        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $list, 'pageClass' => EditPriceList::class])->mountAction(TestAction::make('add')->table()),
        ['unit' => 'b2b.price_lists.hints.unit', 'min_qty' => 'b2b.price_lists.hints.min_qty', 'price' => 'b2b.price_lists.hints.price'],
        true,
    );
    expectHints(Livewire::test(EditPriceList::class, ['record' => $list->id])->mountAction('import'), ['file' => 'b2b.price_lists.hints.file', 'mode' => 'b2b.price_lists.hints.mode'], true);
    expectHints(Livewire::test(ViewCustomer::class, ['record' => $this->owner->uuid])->mountAction('assign_price_list'), ['price_list_id' => 'b2b.price_lists.hints.price_list_id'], true);
    expectHints(
        Livewire::test(ListCustomers::class)->selectTableRecords([$this->owner->id])->mountAction(TestAction::make('assign_price_list')->table()->bulk()),
        ['price_list_id' => 'b2b.price_lists.hints.price_list_id'],
        true,
    );
});

it('keeps the hints of the companies and of their credit terms (HN-17)', function (): void {
    $card = fn (): Testable => Livewire::test(ViewCompany::class, ['record' => $this->company->id]);

    expectHints($card()->mountAction('requisites'), ['inn' => 'b2b.companies.hints.inn', 'kpp' => 'b2b.companies.hints.kpp', 'ogrn' => 'b2b.companies.hints.ogrn'], true);
    expectHints($card()->mountAction('group'), ['group_id' => 'b2b.companies.hints.group_id'], true);
    expectHints($card()->mountAction('assign_price_list'), ['price_list_id' => 'b2b.companies.hints.price_list_id'], true);
    expectHints($card()->mountAction('block'), ['reason' => 'b2b.companies.hints.reason'], true);
    expectHints($card()->mountAction('credit_terms'), ['credit_limit' => 'b2b.credit.hints.credit_limit', 'term_days' => 'b2b.credit.hints.term_days', 'is_active' => 'b2b.credit.hints.is_active', 'note' => 'b2b.credit.hints.note'], true);

    $members = fn (): Testable => Livewire::test(MembersRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class]);

    expectHints($members()->mountAction(TestAction::make('add_member')->table()), ['customer_id' => 'b2b.companies.hints.customer_id', 'role' => 'b2b.companies.hints.role'], true);
    expectHints(
        $members()->mountAction(TestAction::make('edit_member')->table(memberOf($this->company, $this->owner))),
        ['role' => 'b2b.companies.hints.role', 'order_limit' => 'b2b.companies.hints.order_limit', 'sees_all_orders' => 'b2b.companies.hints.sees_all_orders'],
        true,
    );
});

it('keeps the hints of the wholesale decisions (HN-17)', function (): void {
    $new = WholesaleApplication::factory()->create(['customer_id' => Customer::factory()->create()->id]);
    $decided = WholesaleApplication::factory()->create([
        'customer_id' => Customer::factory()->create()->id, 'status' => WholesaleApplicationStatus::Rejected,
    ]);
    $card = fn (WholesaleApplication $application): Testable => Livewire::test(ViewWholesaleApplication::class, ['record' => $application->id]);

    expectHints($card($new)->mountAction('approve'), ['group_id' => 'wholesale.hints.group_id'], true);
    expectHints($card($new)->mountAction('reject'), ['reason' => 'wholesale.hints.reason'], true);
    expectHints($card($decided)->mountAction('return_to_new'), ['comment' => 'wholesale.hints.comment'], true);
});

it('keeps the hints of the integrations: tokens, webhooks and exchange (HN-17)', function (): void {
    expectHints(Livewire::test(CreateApiToken::class), ['abilities' => 'integrations.hints.abilities', 'days' => 'integrations.hints.days', 'allowed_ips' => 'integrations.hints.allowed_ips']);
    expectHints(Livewire::test(CreateWebhookEndpoint::class), ['url' => 'integrations.hints.url', 'events' => 'integrations.hints.events', 'request_types' => 'integrations.hints.request_types', 'is_active' => 'integrations.hints.is_active']);
    expectHints(Livewire::test(CreateExchangeSource::class), [
        'kind' => 'integrations.exchange.hints.kind',
        'url' => 'integrations.exchange.hints.url',
        'auth_header_name' => 'integrations.exchange.hints.auth_header_name',
        'auth_header_value' => 'integrations.exchange.hints.auth_header_value',
        'format' => 'integrations.exchange.hints.format',
        'mode' => 'integrations.exchange.hints.mode',
        'schedule' => 'integrations.exchange.hints.schedule',
        'daily_at' => 'integrations.exchange.hints.daily_at',
        'missing_units' => 'integrations.exchange.hints.missing_units',
        'empty_cell_policy' => 'integrations.exchange.hints.empty_cell_policy',
        'stock_minus_open' => 'integrations.exchange.hints.stock_minus_open',
        'is_active' => 'integrations.exchange.hints.is_active',
    ]);
});

it('keeps the hints of the rules (HN-17)', function (): void {
    expectHints(Livewire::test(CreateAutomationRule::class), [
        'trigger' => 'automation.hints.trigger',
        'is_active' => 'automation.hints.is_active',
        'conditions.statuses' => 'automation.hints.statuses',
        'conditions.types' => 'automation.hints.types',
        'conditions.channels' => 'automation.hints.channels',
        'conditions.group_ids' => 'automation.hints.group_ids',
        'conditions.total_from' => 'automation.hints.total_from',
        'conditions.total_to' => 'automation.hints.total_to',
        'conditions.delivery_methods' => 'automation.hints.delivery_methods',
        'conditions.payment_methods' => 'automation.hints.payment_methods',
        'conditions.has_company' => 'automation.hints.has_company',
        'conditions.category_ids' => 'automation.hints.category_ids',
        'conditions.only_zero' => 'automation.hints.only_zero',
        'conditions.stage' => 'automation.hints.stage',
        'type' => 'automation.hints.type',
        'to' => 'automation.hints.to',
        'user_id' => 'automation.hints.user_id',
        'mode' => 'automation.hints.mode',
        'user_ids' => 'automation.hints.user_ids',
        'replace' => 'automation.hints.replace',
        'tag_id' => 'automation.hints.tag_id',
        'endpoint_id' => 'automation.hints.endpoint_id',
        'text' => 'automation.hints.text',
    ]);
    expectHints(Livewire::test(ListAutomationRules::class)->mountAction('presets'), ['presets' => 'automation.hints.presets'], true);
});

it('says what the chosen staff member gets from a rule that assigns a manager (HN-17)', function (): void {
    Livewire::test(CreateAutomationRule::class)
        ->fillForm(['trigger' => AutomationTrigger::OrderCreated->value])
        ->set('data.actions', ['row' => ['type' => AutomationAction::AssignManager->value, 'mode' => 'user']])
        ->assertSee(__('automation.hints.user_id_assign'))
        ->assertDontSee(__('automation.hints.user_id'))
        ->set('data.actions', ['row' => ['type' => AutomationAction::NotifyTelegram->value, 'to' => 'staff']])
        ->assertSee(__('automation.hints.user_id'))
        ->assertDontSee(__('automation.hints.user_id_assign'));
});

it('hints the order number of «Проверить на заказе» (HN-17)', function (): void {
    $rule = automationRule(AutomationTrigger::OrderCreated, [['type' => AutomationAction::NotifyEmail->value, 'to' => 'shop']]);

    expectHints(Livewire::test(ListAutomationRules::class)->mountAction(TestAction::make('check')->table($rule)), ['number' => 'automation.hints.number'], true);
});

it('keeps the hints of the tags (HN-17)', function (): void {
    expectHints(Livewire::test(ManageTags::class)->mountAction('create'), ['kind' => 'automation.hints.kind', 'position' => 'automation.hints.position'], true);
    expectHints(Livewire::test(ViewCustomer::class, ['record' => $this->owner->uuid])->mountAction('tags'), ['tag_ids' => 'automation.hints.tag_ids'], true);
    expectHints(
        Livewire::test(ListCustomers::class)->selectTableRecords([$this->owner->id])->mountAction(TestAction::make('tags')->table()->bulk()),
        ['tag_ids' => 'automation.hints.tag_ids'],
        true,
    );
});

it('keeps the hints of the automatic discounts (HN-17)', function (): void {
    expectHints(Livewire::test(CreateDiscountRule::class), [
        'public_name' => 'discounts.admin.hints.public_name',
        'is_active' => 'discounts.admin.hints.is_active',
        'type' => 'discounts.admin.hints.type',
        'value' => ['discounts.admin.hints.value_percent'],
        'buy_qty' => 'discounts.admin.hints.buy_qty',
        'nth_percent' => 'discounts.admin.hints.nth_percent',
        'max_repeats' => 'discounts.admin.hints.max_repeats',
        'max_discount' => 'discounts.admin.hints.max_discount',
        'scope' => 'discounts.admin.hints.scope',
        'category_ids' => 'discounts.admin.hints.category_ids',
        'include_subcategories' => 'discounts.admin.hints.include_subcategories',
        'companion_ids' => 'discounts.admin.hints.companions',
        'brands' => 'discounts.admin.hints.brands',
        'min_subtotal' => 'discounts.admin.hints.min_subtotal',
        'min_qty' => 'discounts.admin.hints.min_qty',
        'starts_at' => 'discounts.admin.hints.starts_at',
        'ends_at' => 'discounts.admin.hints.ends_at',
        'group_ids' => 'discounts.admin.hints.group_ids',
        'channels' => 'discounts.admin.hints.channels',
        'priority' => 'discounts.admin.hints.priority',
        'stackable' => 'discounts.admin.hints.stackable',
        'combines_with_promo' => 'discounts.admin.hints.combines_with_promo',
        'applies_to_discounted' => 'discounts.admin.hints.applies_to_discounted',
        'show_hint' => 'discounts.admin.hints.show_hint',
    ]);
    expectHints(Livewire::test(ListDiscountRules::class)->mountAction('preview'), ['at' => 'discounts.preview.hints.at', 'code' => 'discounts.preview.hints.code'], true);
});

it('keeps the hints of the segments (HN-17)', function (): void {
    expectHints(Livewire::test(CreateCustomerSegment::class), [
        'is_active' => 'segments.hints.is_active',
        'registered_mode' => 'segments.hints.registered_mode',
        'registered_days' => 'segments.hints.registered_days',
        'date_from' => 'segments.hints.date_from',
        'date_to' => 'segments.hints.date_to',
        'count_from' => 'segments.hints.count_from',
        'count_to' => 'segments.hints.count_to',
        'total_from' => 'segments.hints.total_from',
        'total_to' => 'segments.hints.total_to',
        'last_mode' => 'segments.hints.last_mode',
        'last_days' => 'segments.hints.last_days',
        'category_ids' => 'segments.hints.category_ids',
        'product_ids' => 'segments.hints.product_ids',
        'period_days' => 'segments.hints.period_days',
        'channels' => 'segments.hints.channels',
        'telegram_value' => 'segments.hints.telegram_value',
        'consent_value' => 'segments.hints.consent_value',
    ]);
});
