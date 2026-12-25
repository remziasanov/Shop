<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\DeliveryPriceSource;
use App\Enums\DeliveryUnavailable;
use App\Enums\ZoneMiss;
use App\Exceptions\DeliveryZoneException;
use App\Filament\Pages\Settings\ManageSalesSettings;
use App\Filament\Resources\DeliveryZones\DeliveryZoneResource;
use App\Filament\Resources\DeliveryZones\Pages\EditDeliveryZone;
use App\Filament\Resources\DeliveryZones\Pages\ListDeliveryZones;
use App\Models\AdminAuditEntry;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\CityKey;
use App\Services\Delivery\DeliveryPrice;
use App\Services\Delivery\DeliveryPricing;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Parcel;
use App\Services\Delivery\ZoneMatcher;
use App\Services\Delivery\ZoneSaver;
use App\Services\Delivery\ZoneWorkbook;
use App\Services\Sales\CheckoutMethods;
use App\Services\Sales\DeliveryOption;
use App\Settings\SalesSettings;
use App\Support\Money;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Support\ImportFiles;

/*
 * DZ-01…DZ-07, DZ-09: zones, tariffs and their admin.
 */

beforeEach(fn () => $this->withoutVite());

function zoneOption(array $method = []): DeliveryOption
{
    zonesShop($method);

    return app(CheckoutMethods::class)->delivery('zones');
}

function zonePrice(DeliveryOption $option, string $region, string $city, int $weight = 1000, int $total = 0, ?string $postal = null): DeliveryPrice
{
    app()->forgetInstance(ZoneMatcher::class);

    return app(DeliveryPricing::class)->price($option, Destination::make($region, $city, $postal), new Parcel($weight, 0, 0, 0, false), $total);
}

it('offers and accepts no zones method while off and reads old rows as fixed (DZ-01, DZ-02)', function (): void {
    zonesShop();
    deliverySettings(['zones_enabled' => false]);

    expect(array_map(fn ($o) => $o->key, app(CheckoutMethods::class)->deliveries()))->toBe(['samovyvoz'])
        ->and(app(CheckoutMethods::class)->allDeliveries())->toHaveCount(1)
        ->and(app(CheckoutMethods::class)->delivery('zones'))->toBeNull();

    $this->actingAs(User::factory()->admin()->create());
    $this->get(DeliveryZoneResource::getUrl())->assertForbidden();
});

it('builds the city key (DZ-03)', function (): void {
    foreach (['Казань', 'г. Казань', 'город  КАЗАНЬ', 'Казань г'] as $value) {
        expect(CityKey::of($value))->toBe('казань', $value);
    }

    expect(CityKey::of('Орёл'))->toBe('орел')->and(CityKey::of('Санкт-Петербург'))->toBe(CityKey::of('санкт  петербург'))
        ->and(Destination::make('16', ' <b> ', '123'))->not->toBeNull()
        ->and(Destination::make('00', 'Казань'))->toBeNull()
        ->and(Destination::make('16', 'Казань', '12')->postalCode)->toBeNull();
});

it('finds the zone: city, then the longest prefix, then the region, then the rest (DZ-04)', function (): void {
    zonesShop();
    makeZone('Казань', [['city', '16', 'г. Казань']]);
    makeZone('Индекс 42', [['postal_prefix', '', '42']]);
    makeZone('Индекс 4200', [['postal_prefix', '', '4200']]);
    makeZone('Татарстан', [['region', '16', '']]);
    $rest = makeZone('Остальная Россия', data: ['is_default' => true]);

    $find = function (string $region, string $city, ?string $postal = null): ?string {
        app()->forgetInstance(ZoneMatcher::class);

        return app(ZoneMatcher::class)->find(Destination::make($region, $city, $postal))['name'] ?? null;
    };

    expect($find('16', 'казань', '420000'))->toBe('Казань')
        ->and($find('16', 'Елабуга', '420011'))->toBe('Индекс 4200')
        ->and($find('16', 'Елабуга', '423600'))->toBe('Индекс 42')
        ->and($find('16', 'Елабуга', '600000'))->toBe('Татарстан')
        ->and($find('63', 'Самара'))->toBe('Остальная Россия');

    // The cached tables follow a change.
    app(ZoneSaver::class)->delete($rest, User::factory()->admin()->create());
    expect($find('63', 'Самара'))->toBeNull();
});

it('prices by weight at every bound, any weight and the surcharge per started kilogram (DZ-05)', function (): void {
    $option = zoneOption();
    makeZone('Область', [['region', '63', '']], [['1', '200', 1, 2], ['5', '300.50']]);
    makeZone('Россия', data: ['is_default' => true], rates: [['5', '650', 4, 8, '60']]);
    makeZone('Москва', [['region', '77', '']], [[null, '100'], ['1', '50']]);

    expect(zonePrice($option, '63', 'Самара', 1000)->price)->toBe(20000)
        ->and(zonePrice($option, '63', 'Самара', 1001)->price)->toBe(30050)
        ->and(zonePrice($option, '63', 'Самара', 5000)->price)->toBe(30050)
        ->and(zonePrice($option, '63', 'Самара', 5001)->unavailable)->toBe(DeliveryUnavailable::TooHeavy)
        ->and(zonePrice($option, '16', 'Казань', 5000)->price)->toBe(65000)
        ->and(zonePrice($option, '16', 'Казань', 5700)->price)->toBe(71000)
        ->and(zonePrice($option, '16', 'Казань', 6001)->price)->toBe(77000)
        ->and(zonePrice($option, '77', 'Москва', 900)->price)->toBe(5000)
        ->and(zonePrice($option, '77', 'Москва', 3000)->price)->toBe(10000);

    // Without weights only the tariffs for any weight apply.
    deliverySettings(['dimensions_enabled' => false]);
    expect(zonePrice($option, '77', 'Москва', 3000)->price)->toBe(10000)
        ->and(zonePrice($option, '63', 'Самара')->unavailable)->toBe(DeliveryUnavailable::NotServed);
});

it('hides the method or leaves the price to the manager outside the zones (DZ-06)', function (): void {
    $hide = zoneOption();
    expect(zonePrice($hide, '63', 'Самара')->unavailable)->toBe(DeliveryUnavailable::NotServed);

    $manager = zoneOption(['zone_miss' => ZoneMiss::Manager->value]);
    $price = zonePrice($manager, '63', 'Самара');
    expect($price->source)->toBe(DeliveryPriceSource::Manager)->and($price->price)->toBe(0)->and($price->confirmed())->toBeFalse();
});

it('keeps «free from» over the tariff (DZ-07)', function (): void {
    $option = zoneOption(['free_from' => 1_000_000]);
    makeZone('Область', [['region', '63', '']], [['5', '300']]);
    $free = zonePrice($option, '63', 'Самара', 1000, 1_000_000);

    expect($free->price)->toBe(0)->and($free->source)->toBe(DeliveryPriceSource::Free)->and($free->calculatedPrice)->toBe(30000)
        ->and(zonePrice($option, '63', 'Самара', 1000, 999_999)->price)->toBe(30000);
});

it('refuses the wrong zone data and names the zone that holds a place (DZ-04, DZ-09)', function (): void {
    zonesShop();
    makeZone('Самара', [['city', '63', 'Самара']], data: ['is_default' => true]);
    $save = fn (array $data) => app(ZoneSaver::class)->save(null, $data + ['name' => 'Другая'], User::factory()->admin()->create());

    expect(fn () => $save(['places' => [['type' => 'city', 'region_code' => '63', 'value' => 'г. Самара']]]))->toThrow(DeliveryZoneException::class, '«Самара»')
        ->and(fn () => $save(['name' => 'самара']))->toThrow(DeliveryZoneException::class)
        ->and(fn () => $save(['is_default' => true]))->toThrow(DeliveryZoneException::class)
        ->and(fn () => $save(['places' => [['type' => 'postal_prefix', 'region_code' => '', 'value' => '1']]]))->toThrow(DeliveryZoneException::class)
        ->and(fn () => $save(['rates' => [['method_code' => 'samovyvoz', 'price' => '1']]]))->toThrow(DeliveryZoneException::class)
        ->and(fn () => $save(['rates' => [['method_code' => 'zones', 'price' => '1'], ['method_code' => 'zones', 'price' => '2']]]))->toThrow(DeliveryZoneException::class)
        ->and(DeliveryZone::query()->count())->toBe(1);
});

it('needs the right for every change (DZ-09, NF-127)', function (): void {
    zonesShop();
    $zone = makeZone('Зона');
    $viewer = User::factory()->manager()->create();

    expect(fn () => app(ZoneSaver::class)->save($zone, ['name' => 'Новая'], $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ZoneSaver::class)->delete($zone, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ZoneWorkbook::class)->import('x', $viewer))->toThrow(AuthorizationException::class);

    $this->actingAs($viewer);
    Livewire::test(ListDeliveryZones::class)->assertOk()->assertActionVisible('checkAddress')->assertActionHidden('upload')->assertActionHidden('create');
    $this->get(DeliveryZoneResource::getUrl('create'))->assertForbidden();
    $this->get(DeliveryZoneResource::getUrl('edit', ['record' => $zone]))->assertForbidden();
});

it('saves a zone through the form and checks an address (DZ-09)', function (): void {
    zonesShop();
    $zone = makeZone('Область', [['region', '63', '']], [['5', '450', 2, 3]]);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(EditDeliveryZone::class, ['record' => $zone->getRouteKey()])
        ->assertFormSet(['name' => 'Область'])
        ->fillForm(['name' => 'Самарская область'])
        ->call('save')->assertHasNoFormErrors();

    expect($zone->fresh()->name)->toBe('Самарская область')->and($zone->rates()->first()->price)->toBe('450.00')
        ->and(AdminAuditEntry::query()->where('action', AuditAction::DeliveryZoneSaved->value)->count())->toBe(2);

    Livewire::test(ListDeliveryZones::class)
        ->callAction('checkAddress', ['region' => '63', 'city' => 'Тольятти', 'weight' => '3'])
        ->assertNotified(Notification::make()->info()->persistent()->title('Тольятти')
            ->body('Зона: Самарская область<br>Курьерская доставка: '.Money::format(45000).', 2–3 дня'));
});

it('downloads the zones and loads them back; an error changes nothing (DZ-09)', function (): void {
    zonesShop();
    makeZone('Самара', [['city', '63', 'Самара']], [['1', '200', 1, 1], ['5', '300', 1, 1, '40']]);
    $admin = User::factory()->admin()->create();
    $path = ImportFiles::tempPath('xlsx');
    app(ZoneWorkbook::class)->export($path, $admin);

    expect(app(ZoneWorkbook::class)->import($path, $admin))->toBe(1)
        ->and(DeliveryZone::query()->sole()->rates()->count())->toBe(2)
        ->and(DeliveryZone::query()->sole()->places()->sole()->value)->toBe('самара');

    $bad = ImportFiles::xlsx([
        'Зоны' => [['Зона', 'Активна', 'Остальные адреса', 'Порядок', 'Тип места', 'Регион', 'Город или индекс'], ['Самара', 'да', 'нет', 0, 'Город', 'Самарская область', 'Самара'], ['Новая', 'да', 'нет', 0, 'Регион целиком', 'Самарская область', '']],
        'Тарифы' => [['Зона', 'Способ получения', 'Вес до, кг', 'Цена, ₽', 'Дней от', 'Дней до', 'Доплата за кг, ₽'], ['Новая', 'Курьерская доставка', 1, -5, '', '', '']],
    ]);

    expect(fn () => app(ZoneWorkbook::class)->import($bad, $admin))->toThrow(DeliveryZoneException::class)
        ->and(DeliveryZone::query()->pluck('name')->all())->toBe(['Самара'])
        ->and(DeliveryZone::query()->sole()->places()->count())->toBe(1);

    $this->actingAs($admin);
    Livewire::test(ListDeliveryZones::class)
        ->callAction('upload', ['file' => UploadedFile::fake()->createWithContent('zones.xlsx', (string) file_get_contents($path))])
        ->assertHasNoActionErrors();
    expect(AdminAuditEntry::query()->where('action', AuditAction::DeliveryZonesImported->value)->count())->toBe(2);
});

it('sets the kind of a method and keeps it when zones are switched off (DZ-02)', function (): void {
    zonesShop();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSalesSettings::class)->call('save')->assertHasNoFormErrors();
    expect(app(SalesSettings::class)->refresh()->delivery_methods[1]['kind'])->toBe('zones');

    deliverySettings(['zones_enabled' => false]);
    Livewire::test(ManageSalesSettings::class)->call('save')->assertHasNoFormErrors();
    $rows = app(SalesSettings::class)->refresh()->delivery_methods;

    expect($rows[1]['kind'])->toBe('zones')->and($rows[1]['code'])->toBe('zones');
});
