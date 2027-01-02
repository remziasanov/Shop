<?php

declare(strict_types=1);

use App\Enums\TagKind;
use App\Enums\TagTone;
use App\Filament\Pages\Debts;
use App\Filament\Pages\PhoneVerificationJournal;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\GiftCertificates\Pages\ListGiftCertificates;
use App\Filament\Resources\MarketingMessages\Pages\ListMarketingMessages;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\PromoCodeBatches\Pages\ListPromoCodeBatches;
use App\Filament\Resources\PromoLinks\Pages\ListPromoLinks;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\Stocktakes\Pages\ListStocktakes;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Models\Tag;
use App\Models\User;
use App\Settings\LoyaltySettings;
use App\Settings\OrderDeskSettings;
use App\Settings\WarehouseSettings;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** @return array<string, class-string> list id => the page that holds the table of the list (every menu table) */
function adminListPages(): array
{
    $panel = Filament::getPanel('admin');
    $pages = [];

    foreach ($panel->getResources() as $resource) {
        $page = $resource::getPages()['index']->getPage();
        $pages[Str::after($page::helpPageId(), 'list_')] = $page;
    }

    // Custom pages with a table of their own; a new one fails the guard below until it is listed here.
    foreach ($panel->getPages() as $page) {
        if (is_subclass_of($page, HasTable::class)) {
            $id = [Debts::class => 'debts', PhoneVerificationJournal::class => 'phone_verifications'][$page] ?? 'missing_'.$page;
            $pages[$id] = $page;
        }
    }

    return $pages;
}

/** The table of a page without mounting it, so the switched-off sections are checked too. */
function unmountedTable(string $page): Table
{
    $component = app($page);
    $table = Table::make($component);

    if (method_exists($page, 'getResource')) {
        $page::getResource()::configureTable($table);
    }

    return $component->table($table);
}

/** @return list<string> the names of the buttons shown on the empty table */
function emptyStateButtons(Table $table): array
{
    return array_values(array_map(
        fn (Action $action): string => (string) $action->getName(),
        array_filter($table->getEmptyStateActions(), fn (Action $action): bool => $action->isVisible()),
    ));
}

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('gives every table of the menu its own empty state (HN-12, NF-190)', function () {
    $pages = adminListPages();
    $headings = [];

    expect(count($pages))->toBeGreaterThan(50);

    foreach ($pages as $id => $page) {
        $table = unmountedTable($page);

        expect(trans()->has("help_lists.{$id}.heading"))->toBeTrue($page)
            ->and(trans()->has("help_lists.{$id}.description"))->toBeTrue($page)
            ->and($table->getEmptyStateHeading())->toBe(__("help_lists.{$id}.heading"), $page)
            ->and($table->getEmptyStateDescription())->toBe(__("help_lists.{$id}.description"), $page)
            ->and($table->getEmptyStateHeading())->not->toStartWith('Не найдено', $page);
        $headings[] = $id;
    }

    // No text without a table.
    expect(array_keys(trans('help_lists')))->toEqualCanonicalizing([...$headings, 'nothing_found']);
});

it('says «Ничего не найдено» when a search finds nothing (HN-12)', function () {
    Livewire::test(ListProducts::class)
        ->assertSee(__('help_lists.products.heading'))
        ->assertDontSee(__('help_lists.nothing_found.heading'))
        ->searchTable('нет такого товара')
        ->assertSee(__('help_lists.nothing_found.heading'))
        ->assertSee(__('help_lists.nothing_found.description'))
        ->assertDontSee(__('help_lists.products.description'));
});

it('says «Ничего не найдено» when a filter finds nothing (HN-12)', function () {
    Livewire::test(ListProducts::class)
        ->filterTable('is_active', true)
        ->assertSee(__('help_lists.nothing_found.heading'));
});

it('keeps the own text while only the default filter of a list is on', function () {
    $warehouse = app(WarehouseSettings::class);
    $warehouse->journal_enabled = true;
    $warehouse->save();

    Livewire::test(ListStockMovements::class)
        ->assertSee(__('help_lists.stock_movements.heading'))
        ->filterTable('period', ['preset' => 'today'])
        ->assertSee(__('help_lists.nothing_found.heading'));

    Livewire::test(ListPromoLinks::class)
        ->assertSee(__('help_lists.promo_links.heading'))
        ->filterTable('is_system', true)
        ->assertSee(__('help_lists.nothing_found.heading'));
});

it('counts a date range as a filter', function () {
    $table = unmountedTable(ListMarketingMessages::class);
    $livewire = $table->getLivewire();

    expect($table->getEmptyStateHeading())->toBe(__('help_lists.marketing_messages.heading'));
    $livewire->tableFilters = ['period' => ['from' => '2020-01-01', 'until' => null]];
    expect($table->getEmptyStateHeading())->toBe(__('help_lists.nothing_found.heading'));
});

it('offers the first action to those who may do it only (HN-12)', function () {
    $orderDesk = app(OrderDeskSettings::class);
    $orderDesk->manual_order_enabled = true;
    $orderDesk->save();
    $warehouse = app(WarehouseSettings::class);
    $warehouse->stocktaking_enabled = true;
    $warehouse->save();
    $loyalty = app(LoyaltySettings::class);
    $loyalty->certificates_enabled = true;
    $loyalty->save();

    $expected = [
        ListProducts::class => ['create'],
        ListOrders::class => ['create_order'],
        ListExports::class => ['new_export'],
        ListStocktakes::class => ['start'],
        ManageTags::class => ['create'],
        ListGiftCertificates::class => ['issue'],
        ListPromoCodeBatches::class => ['generate'],
    ];

    foreach ($expected as $page => $names) {
        expect(emptyStateButtons(unmountedTable($page)))->toBe($names, $page);
    }

    $this->actingAs(staffWith(['products.view', 'orders.view', 'promo_codes.view', 'gift_certificates.view']));

    foreach (array_keys($expected) as $page) {
        // Whoever opens the export list may export, so that button stays.
        expect(emptyStateButtons(unmountedTable($page)))->toBe($page === ListExports::class ? ['new_export'] : [], $page);
    }
});

it('offers every create button to the administrator only', function () {
    $pages = adminListPages();
    $withButtons = array_filter($pages, fn (string $page): bool => emptyStateButtons(unmountedTable($page)) !== []);

    expect(count($withButtons))->toBeGreaterThan(20);

    $this->actingAs(staffWith(['orders.view']));

    foreach ($withButtons as $id => $page) {
        if ($page !== ListExports::class) {
            expect(emptyStateButtons(unmountedTable($page)))->toBe([], $id);
        }
    }
});

it('adds no query to a list page (NF-190)', function () {
    $table = unmountedTable(ListProducts::class);
    // The filters read their settings once, as on any rendering of the table.
    $table->getEmptyStateHeading();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $table->getEmptyStateHeading();
    $table->getEmptyStateDescription();
    $table->getEmptyStateIcon();

    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('opens the create page or the window from the empty table (HN-12)', function () {
    $products = Livewire::test(ListProducts::class)->instance()->getTable();

    expect($products->getEmptyStateActions()[0]->getUrl())->toBe(ProductResource::getUrl('create'));

    automationOn();

    Livewire::test(ManageTags::class)
        ->callAction(TestAction::make('create')->table(), data: ['name' => 'Подарок', 'kind' => TagKind::Order->value, 'tone' => TagTone::cases()[0]->value])
        ->assertHasNoFormErrors();

    expect(Tag::query()->where('name', 'Подарок')->exists())->toBeTrue();
});
