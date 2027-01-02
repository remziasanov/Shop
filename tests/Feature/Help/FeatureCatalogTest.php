<?php

declare(strict_types=1);

use App\Enums\FeatureArea;
use App\Filament\Pages\Settings\FeatureOverview;
use App\Filament\Pages\Settings\ManageCatalogSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Models\User;
use App\Services\Help\Feature;
use App\Services\Help\FeatureCatalog;
use App\Services\Users\PermissionRegistry;
use App\Settings\CatalogSettings;
use App\Settings\DeliverySettings;
use App\Settings\HelpSettings;
use App\Settings\ReviewSettings;
use App\Settings\SalesSettings;
use Filament\Schemas\Components\Tabs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Spatie\LaravelSettings\Settings;

/** @return list<string> `Class::property` of every boolean switch in app/Settings (NF-187) */
function featureSwitches(): array
{
    $switches = [];

    foreach (glob(app_path('Settings/*.php')) as $file) {
        $class = 'App\\Settings\\'.basename($file, '.php');

        if (! is_subclass_of($class, Settings::class)) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();

            if ($property->getDeclaringClass()->getName() === $class && (string) $property->getType() === 'bool' && (str_ends_with($name, '_enabled') || $name === 'enabled')) {
                $switches[] = $class.'::'.$name;
            }
        }
    }

    return $switches;
}

function setSetting(string $class, string $property, bool $value): void
{
    $settings = app($class);
    $settings->{$property} = $value;
    $settings->save();
}

it('has every switch in the catalog or in the exceptions, and nothing stale (NF-187)', function () {
    $listed = array_map(fn (Feature $f): string => $f->settings.'::'.$f->property, array_values(app(FeatureCatalog::class)->all()));
    $switches = featureSwitches();

    expect($switches)->not->toBeEmpty()
        ->and(array_diff($switches, $listed, array_keys(FeatureCatalog::EXCEPTIONS)))->toBe([])
        ->and(array_diff($listed, $switches))->toBe([])
        ->and(array_diff(array_keys(FeatureCatalog::EXCEPTIONS), $switches))->toBe([])
        ->and(array_intersect($listed, array_keys(FeatureCatalog::EXCEPTIONS)))->toBe([])
        ->and(count(array_unique($listed)))->toBe(count($listed));

    foreach (FeatureCatalog::EXCEPTIONS as $reason) {
        expect($reason)->not->toBe('');
    }
});

it('gives every entry texts, an existing right and texts for its conditions (NF-187)', function () {
    $rights = PermissionRegistry::all();
    $needs = [];

    foreach (app(FeatureCatalog::class)->all() as $key => $feature) {
        expect(Lang::has('help_features.features.'.$key.'.title'))->toBeTrue($key)
            ->and(Lang::has('help_features.features.'.$key.'.description'))->toBeTrue($key)
            ->and(Lang::has('help_features.areas.'.$feature->area->value))->toBeTrue($key)
            ->and($rights)->toContain($feature->permission())
            ->and($feature->tab === null || Lang::has($feature->tab))->toBeTrue($key);

        foreach ($feature->dependencies as $dependency) {
            expect(Lang::has('help_features.needs.'.$dependency->key))->toBeTrue($dependency->key);
            $dependency->met();
            $needs[$dependency->key] = true;
        }
    }

    // Every text of the file is used.
    expect(array_keys(trans('help_features.features')))->toEqualCanonicalizing(array_keys(app(FeatureCatalog::class)->all()))
        ->and(array_keys(trans('help_features.needs')))->toEqualCanonicalizing(array_keys($needs));

    $code = file_get_contents(app_path('Filament/Support/FeatureStatus.php'))
        .file_get_contents(app_path('Filament/Pages/Settings/FeatureOverview.php'))
        .file_get_contents(resource_path('views/filament/pages/feature-overview.blade.php'))
        .file_get_contents(app_path('Services/Help/Feature.php'));

    // Keys built from a state, e.g. «'help_features.page.'.($on ? 'on' : 'off')»; every other key is written out.
    $dynamic = [
        'page' => ['on', 'off', 'blocked', 'met', 'unmet'],
        'status' => ['on', 'off', 'blocked', 'on_list', 'off_list'],
    ];

    foreach ($dynamic as $group => $built) {
        expect(array_diff($built, array_keys(trans('help_features.'.$group))))->toBe([]);

        foreach (array_diff(array_keys(trans('help_features.'.$group)), $built) as $key) {
            expect(preg_match("/help_features\.{$group}\.{$key}(?![a-z_])/", $code))->toBe(1, "help_features.{$group}.{$key}");
        }
    }

    expect(array_keys(trans('help_features.areas')))->toEqualCanonicalizing(array_column(FeatureArea::cases(), 'value'));
});

it('opens the page and the tab of every entry (HN-09)', function () {
    $this->actingAs(User::factory()->admin()->create());

    foreach (app(FeatureCatalog::class)->all() as $key => $feature) {
        $this->get($feature->url())->assertOk();
        expect($feature->location())->not->toContain('help_features');

        if (! str_contains($feature->url(), '?tab=')) {
            continue;
        }

        parse_str((string) parse_url($feature->url(), PHP_URL_QUERY), $query);
        $component = Livewire::withQueryParams($query)->test($feature->page);
        $tabs = collect($component->instance()->getSchema('form')->getComponents())->whereInstanceOf(Tabs::class)->first();
        $active = array_values($tabs->getChildSchema()->getComponents())[$tabs->getActiveTab() - 1];

        expect($active->getLabel())->toBe($feature->tabLabel(), $key);
    }

    expect(app(FeatureCatalog::class)->find('bundles')->url())->toContain('?tab=');
});

it('places a status line for every function, except where the page has its own', function () {
    $code = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament/Pages/Settings'))) as $file) {
        $code .= $file->isFile() ? file_get_contents($file->getPathname()) : '';
    }

    preg_match_all('/FeatureStatus::make\((\[[^\]]*\]|\'\w+\')/', $code, $matches);
    preg_match_all("/'(\w+)'/", implode(' ', $matches[1]), $keys);

    // «Сертификаты и бонусы» already says the state of its three functions.
    $own = ['certificates', 'points', 'referral'];

    expect(array_values(array_diff(array_keys(app(FeatureCatalog::class)->all()), $keys[1], $own)))->toBe([])
        ->and(count($keys[1]))->toBe(count(array_unique($keys[1])))
        ->and(array_intersect($keys[1], $own))->toBe([]);
});

it('lists the functions by area with their state and a link (HN-05)', function () {
    $this->actingAs(User::factory()->admin()->create());
    setSetting(ReviewSettings::class, 'enabled', false);

    $this->get(FeatureOverview::getUrl())
        ->assertOk()
        ->assertSee(__('help_features.page.intro'))
        ->assertSee(__('help_features.areas.marketing'))
        ->assertSee('Отзывы о товарах')
        ->assertSee(ManageReviewSettings::getUrl())
        ->assertSeeInOrder(['data-feature="reviews"', __('help_features.page.off')], false);

    setSetting(ReviewSettings::class, 'enabled', true);

    $this->get(FeatureOverview::getUrl())->assertSeeInOrder(['data-feature="reviews"', __('help_features.page.on')], false);
});

it('says when a switched on function does not act yet', function () {
    $this->actingAs(User::factory()->admin()->create());
    setSetting(DeliverySettings::class, 'carriers_enabled', true);

    $this->get(FeatureOverview::getUrl())
        ->assertSeeInOrder(['data-feature="carriers"', __('help_features.page.blocked'), __('help_features.needs.dimensions'), __('help_features.page.unmet')], false);
});

it('shows only what the person may change (D-429)', function () {
    $this->actingAs(staffWith(['settings.reviews.update', 'settings.catalog.view']));

    expect(FeatureOverview::canAccess())->toBeTrue()
        ->and(array_keys(app(FeatureCatalog::class)->visibleTo(auth()->user())))->toEqualCanonicalizing(['reviews', 'review_requests']);

    $this->get(FeatureOverview::getUrl())
        ->assertOk()
        ->assertSee('Отзывы о товарах')
        ->assertDontSee('data-feature="wishlist"', false);
});

it('is hidden from those who may change no function', function (Closure $user) {
    $this->actingAs($user());

    expect(FeatureOverview::canAccess())->toBeFalse();
    $this->get(FeatureOverview::getUrl())->assertForbidden();
})->with([
    'the Manager' => [fn () => User::factory()->manager()->create()],
    'view rights only' => [fn () => staffWith(['settings.reviews.view', 'settings.catalog.view'])],
    'a settings page without functions' => [fn () => staffWith(['settings.general.update'])],
]);

it('reads only settings (NF-184)', function () {
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(FeatureOverview::class)->assertOk();

    DB::enableQueryLog();
    DB::flushQueryLog();
    Livewire::test(FeatureOverview::class)->assertOk();
    $tables = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => preg_match('/from\s+["`](settings|roles|role_permissions)["`]/i', $sql) !== 1);
    DB::disableQueryLog();

    expect(array_values($tables))->toBe([]);
});

it('shows the state of a function above its fields and follows the setting (HN-06)', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageReviewSettings::class)->assertSee(__('help_features.status.off'));

    setSetting(ReviewSettings::class, 'enabled', true);

    Livewire::test(ManageReviewSettings::class)->assertSee(__('help_features.status.on'));
});

it('says that «Сообщить о поступлении» needs stock tracking', function () {
    $this->actingAs(User::factory()->admin()->create());
    setSetting(CatalogSettings::class, 'stock_subscriptions_enabled', true);
    setSetting(SalesSettings::class, 'stock_tracking', false);

    expect(app(FeatureCatalog::class)->find('stock_subscriptions')->unmet())->toHaveCount(1);

    Livewire::test(ManageCatalogSettings::class)
        ->assertSee('Нужно: '.__('help_features.needs.stock_tracking'));

    setSetting(SalesSettings::class, 'stock_tracking', true);

    expect(app(FeatureCatalog::class)->find('stock_subscriptions')->unmet())->toBe([]);
});

it('names what the function still needs (HN-06)', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageDeliverySettings::class)->assertSee(__('help_features.needs.dimensions'));

    setSetting(DeliverySettings::class, 'carriers_enabled', true);

    Livewire::test(ManageDeliverySettings::class)->assertSee(__('help_features.status.blocked'));
});

it('lists several functions of one section in one line', function () {
    $this->actingAs(User::factory()->admin()->create());
    setSetting(CatalogSettings::class, 'wishlist_enabled', false);

    Livewire::test(ManageCatalogSettings::class)
        ->assertSee('Выключено: «Избранное».')
        ->assertSee('«С этим покупают»');
});

it('keeps the stage 36 notes in the new line', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageIntegrationSettings::class)
        ->assertSee(__('integrations.state.no_endpoints'))
        ->assertSee(__('help_features.needs.contacts_policy'));
});

it('hides the status lines while the hints are off (HN-01)', function () {
    $this->actingAs(User::factory()->admin()->create());
    setSetting(HelpSettings::class, 'hints_enabled', false);

    Livewire::test(ManageReviewSettings::class)->assertDontSee(__('help_features.status.off'));
    Livewire::test(ManageIntegrationSettings::class)
        ->assertDontSee(__('help_features.status.off'))
        ->assertDontSee(__('integrations.state.no_endpoints'));
});

it('puts a title that carries its own quotes into the status line once', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    foreach (glob(app_path('Filament/Pages/Settings/Manage*.php')) as $file) {
        $page = 'App\\Filament\\Pages\\Settings\\'.basename($file, '.php');
        $html = (string) $this->get($page::getUrl())->assertOk()->getContent();

        expect($html)->not->toContain('««')->not->toContain('»»');
    }
});
