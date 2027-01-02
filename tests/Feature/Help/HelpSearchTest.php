<?php

declare(strict_types=1);

use App\Filament\Pages\HelpCenter;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Support\HelpSearchProvider;
use App\Models\User;
use App\Services\Help\SettingsTabs;
use App\Settings\HelpSettings;
use Filament\Facades\Filament;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Schemas\Components\Tabs;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/** @return array<string, array<string, string>> group => title => url */
function headerSearch(string $query): array
{
    $found = [];

    foreach (app(HelpSearchProvider::class)->getResults($query)->getCategories() as $group => $results) {
        foreach ($results as $result) {
            $found[$group][(string) $result->title] = $result->url;
        }
    }

    return $found;
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('is the search provider of the panel (HN-11)', function (): void {
    expect(Filament::getPanel('admin')->getGlobalSearchProvider())->toBeInstanceOf(HelpSearchProvider::class);
});

it('finds a settings page, its tab, a function and an article, with links to them (HN-11)', function (): void {
    actingAs(User::factory()->admin()->create());

    $found = headerSearch('зоны тарифы');

    expect($found[__('help_center.search.groups.settings')][__('delivery_settings.tabs.zones')])
        ->toBe(SettingsTabs::url(ManageDeliverySettings::class, 'delivery_settings.tabs.zones'))
        ->and($found)->toHaveKeys([__('help_center.search.groups.features'), __('help_center.search.groups.help')])
        ->and($found[__('help_center.search.groups.help')])->toHaveKey(__('help_center.articles.delivery'));

    $found = headerSearch('доставка');
    expect($found[__('help_center.search.groups.settings')]['Доставка'])->toBe(ManageDeliverySettings::getUrl())
        ->and($found[__('help_center.search.groups.help')]['Доставка'])->toBe(HelpCenter::getUrl(['article' => 'delivery']));
});

it('shows only what the person may open (D-433)', function (): void {
    actingAs(User::factory()->manager()->create());

    $found = headerSearch('доставка');

    expect($found)->not->toHaveKeys([__('help_center.search.groups.settings'), __('help_center.search.groups.features')]);

    actingAs(staffWith(['settings.delivery.view', 'products.view']));
    $found = headerSearch('доставка');

    expect($found)->toHaveKey(__('help_center.search.groups.settings'))
        ->not->toHaveKey(__('help_center.search.groups.features'));
});

it('leaves out the help while it is off (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());
    $settings = app(HelpSettings::class);
    $settings->center_enabled = false;
    $settings->save();

    expect(headerSearch('доставка'))->toHaveKey(__('help_center.search.groups.settings'))
        ->not->toHaveKey(__('help_center.search.groups.help'));
});

it('makes no query of its own (NF-190)', function (string $role): void {
    actingAs(User::factory()->{$role}()->create());
    $count = function (object $provider): int {
        $provider->getResults('доставка');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $provider->getResults('доставка');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($count(app(HelpSearchProvider::class)))->toBeLessThanOrEqual($count(app(DefaultGlobalSearchProvider::class)));
})->with(['admin', 'manager']);

it('lists every tab of every settings page and no other (NF-190)', function (): void {
    actingAs(User::factory()->admin()->create());
    $checked = [];

    foreach (glob(app_path('Filament/Pages/Settings/Manage*.php')) as $file) {
        $page = 'App\\Filament\\Pages\\Settings\\'.basename($file, '.php');
        $schema = Livewire::test($page)->instance()->getSchema('form');
        $tabs = [];

        foreach ($schema->getComponents(withHidden: true) as $component) {
            if (! $component instanceof Tabs) {
                continue;
            }

            expect($component->isTabPersistedInQueryString())->toBeTrue($page);

            foreach ($component->getChildSchema()->getComponents(withHidden: true) as $tab) {
                $tabs[] = $tab->getKey(isAbsolute: false);
            }
        }

        $listed = array_map(SettingsTabs::queryValue(...), array_values(SettingsTabs::TABS[$page] ?? []));

        expect($listed)->toEqualCanonicalizing($tabs, $page);
        $checked[] = $page;
    }

    expect(array_diff(array_keys(SettingsTabs::TABS), $checked))->toBe([]);
});
