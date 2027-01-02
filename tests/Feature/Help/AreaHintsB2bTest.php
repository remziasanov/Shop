<?php

declare(strict_types=1);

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
 * label keep a hint. This list is the «перечень полей» of HN-17 for these areas (D-439).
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
 * @param  array<string, list<bool>>  $fields  name => «has a helper text» of every component with this name
 */
function areaHintWalk(array $components, array &$fields): void
{
    foreach ($components as $component) {
        if (! $component instanceof Component) {
            continue;
        }

        if ($component instanceof Field) {
            $hinted = false;

            foreach ($component->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents(withHidden: true) ?? [] as $content) {
                if ($content instanceof Text && filled($content->getContent())) {
                    $hinted = ! preg_match('/\b[a-z_]+\.hints\./', (string) $content->getContent());
                }
            }

            $fields[$component->getName()][] = $hinted;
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
 * Every listed field is in the form and each of its components has a helper text.
 *
 * @param  list<string>  $names
 */
function expectHints(Testable $page, array $names, bool $action = false): void
{
    $livewire = $page->instance();
    $schema = $livewire->getSchema($action ? $livewire->getMountedActionSchemaName() : 'form');
    expect($schema)->not->toBeNull();

    $fields = [];
    areaHintWalk($schema->getComponents(withActions: false, withHidden: true), $fields);

    $bare = array_values(array_filter($names, fn (string $name): bool => ! isset($fields[$name]) || in_array(false, $fields[$name], true)));

    expect($bare)->toBe([]);
}

it('keeps the hints of the price lists (HN-17)', function (): void {
    $list = contractList(customer: $this->owner);

    expectHints(Livewire::test(CreatePriceList::class), ['code', 'valid_from', 'valid_until', 'is_active']);
    expectHints(
        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $list, 'pageClass' => EditPriceList::class])->mountAction(TestAction::make('add')->table()),
        ['unit', 'min_qty', 'price'],
        true,
    );
    expectHints(Livewire::test(EditPriceList::class, ['record' => $list->id])->mountAction('import'), ['file', 'mode'], true);
    expectHints(Livewire::test(ViewCustomer::class, ['record' => $this->owner->uuid])->mountAction('assign_price_list'), ['price_list_id'], true);
    expectHints(
        Livewire::test(ListCustomers::class)->selectTableRecords([$this->owner->id])->mountAction(TestAction::make('assign_price_list')->table()->bulk()),
        ['price_list_id'],
        true,
    );
});

it('keeps the hints of the companies and of their credit terms (HN-17)', function (): void {
    $card = fn (): Testable => Livewire::test(ViewCompany::class, ['record' => $this->company->id]);

    expectHints($card()->mountAction('requisites'), ['inn', 'kpp', 'ogrn'], true);
    expectHints($card()->mountAction('group'), ['group_id'], true);
    expectHints($card()->mountAction('assign_price_list'), ['price_list_id'], true);
    expectHints($card()->mountAction('block'), ['reason'], true);
    expectHints($card()->mountAction('credit_terms'), ['credit_limit', 'term_days', 'is_active', 'note'], true);

    $members = fn (): Testable => Livewire::test(MembersRelationManager::class, ['ownerRecord' => $this->company, 'pageClass' => ViewCompany::class]);

    expectHints($members()->mountAction(TestAction::make('add_member')->table()), ['customer_id', 'role'], true);
    expectHints(
        $members()->mountAction(TestAction::make('edit_member')->table(memberOf($this->company, $this->owner))),
        ['role', 'order_limit', 'sees_all_orders'],
        true,
    );
});

it('keeps the hints of the wholesale decisions (HN-17)', function (): void {
    $new = WholesaleApplication::factory()->create(['customer_id' => Customer::factory()->create()->id]);
    $decided = WholesaleApplication::factory()->create([
        'customer_id' => Customer::factory()->create()->id, 'status' => WholesaleApplicationStatus::Rejected,
    ]);
    $card = fn (WholesaleApplication $application): Testable => Livewire::test(ViewWholesaleApplication::class, ['record' => $application->id]);

    expectHints($card($new)->mountAction('approve'), ['group_id'], true);
    expectHints($card($new)->mountAction('reject'), ['reason'], true);
    expectHints($card($decided)->mountAction('return_to_new'), ['comment'], true);
});

it('keeps the hints of the integrations: tokens, webhooks and exchange (HN-17)', function (): void {
    expectHints(Livewire::test(CreateApiToken::class), ['abilities', 'days', 'allowed_ips']);
    expectHints(Livewire::test(CreateWebhookEndpoint::class), ['url', 'events', 'request_types', 'is_active']);
    expectHints(Livewire::test(CreateExchangeSource::class), [
        'kind', 'url', 'auth_header_name', 'auth_header_value', 'format', 'mode', 'schedule', 'daily_at', 'missing_units',
        'empty_cell_policy', 'stock_minus_open', 'is_active',
    ]);
});

it('keeps the hints of the rules (HN-17)', function (): void {
    expectHints(Livewire::test(CreateAutomationRule::class), [
        'trigger', 'is_active', 'conditions.statuses', 'conditions.types', 'conditions.channels', 'conditions.group_ids',
        'conditions.total_from', 'conditions.total_to', 'conditions.delivery_methods', 'conditions.payment_methods',
        'conditions.has_company', 'conditions.category_ids', 'conditions.only_zero', 'conditions.stage',
        'type', 'to', 'user_id', 'mode', 'user_ids', 'replace', 'tag_id', 'endpoint_id', 'text',
    ]);
    expectHints(Livewire::test(ListAutomationRules::class)->mountAction('presets'), ['presets'], true);
});

it('keeps the hints of the tags (HN-17)', function (): void {
    expectHints(Livewire::test(ManageTags::class)->mountAction('create'), ['kind', 'position'], true);
    expectHints(Livewire::test(ViewCustomer::class, ['record' => $this->owner->uuid])->mountAction('tags'), ['tag_ids'], true);
    expectHints(
        Livewire::test(ListCustomers::class)->selectTableRecords([$this->owner->id])->mountAction(TestAction::make('tags')->table()->bulk()),
        ['tag_ids'],
        true,
    );
});

it('keeps the hints of the automatic discounts (HN-17)', function (): void {
    expectHints(Livewire::test(CreateDiscountRule::class), [
        'public_name', 'is_active', 'type', 'value', 'buy_qty', 'nth_percent', 'max_repeats', 'max_discount', 'scope',
        'include_subcategories', 'companion_ids', 'brands', 'min_subtotal', 'min_qty', 'starts_at', 'ends_at', 'group_ids',
        'channels', 'priority', 'stackable', 'combines_with_promo', 'applies_to_discounted', 'show_hint',
    ]);
    expectHints(Livewire::test(ListDiscountRules::class)->mountAction('preview'), ['at', 'code'], true);
});

it('keeps the hints of the segments (HN-17)', function (): void {
    expectHints(Livewire::test(CreateCustomerSegment::class), [
        'is_active', 'registered_days', 'date_from', 'date_to', 'count_from', 'count_to', 'total_from', 'total_to', 'last_days',
        'category_ids', 'product_ids', 'period_days', 'channels', 'telegram_value', 'consent_value',
    ]);
});
