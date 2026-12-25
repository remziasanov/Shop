<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\DeliveryKind;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Models\AdminAuditEntry;
use App\Models\DeliveryCity;
use App\Models\DeliveryCounter;
use App\Models\DeliveryRequest;
use App\Models\DeliverySyncRun;
use App\Models\DeliveryZone;
use App\Models\DeliveryZonePlace;
use App\Models\DeliveryZoneRate;
use App\Models\OrderDelivery;
use App\Models\PickupPoint;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Users\PermissionRegistry;
use App\Settings\DeliverySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
 * NF-126, NF-127, NF-134: settings (everything off), the page and its tabs, rights and the schema of stage 32.
 */

beforeEach(fn () => $this->withoutVite());

it('has every switch off after the migrations (NF-126)', function (): void {
    $settings = app(DeliverySettings::class);

    foreach (['dimensions', 'zones', 'carriers', 'cdek', 'pochta', 'boxberry', 'yandex', 'pickup', 'pickup_map', 'shipments', 'tracking', 'address_hints'] as $switch) {
        expect($settings->{$switch.'_enabled'})->toBeFalse($switch);
    }

    expect($settings->auto_shipped)->toBeFalse()->and($settings->auto_completed)->toBeFalse()
        ->and($settings->default_weight_g)->toBe(500)->and($settings->no_delivery_text)->toBeNull();
});

it('gives a part no effect while its parent is off (NF-126)', function (): void {
    deliverySettings(['carriers_enabled' => true]);
    expect(app(DeliveryFeatures::class)->carriers())->toBeFalse()->and(app(DeliveryFeatures::class)->allows(DeliveryKind::Carrier))->toBeFalse();

    deliverySettings(['dimensions_enabled' => true]);
    expect(app(DeliveryFeatures::class)->carriers())->toBeTrue()
        // Carrier methods arrive with part 2 of the stage.
        ->and(app(DeliveryFeatures::class)->allows(DeliveryKind::Carrier))->toBeFalse();
});

it('shows only the tabs that are live and saves them (NF-126)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageDeliverySettings::class)
        ->assertOk()
        ->assertSee(__('delivery_settings.tabs.dimensions'))
        ->assertSee(__('delivery_settings.tabs.zones'))
        ->assertDontSee(__('delivery_settings.tabs.carriers'))
        ->assertDontSee(__('delivery_settings.tabs.pickup'))
        ->assertDontSee(__('delivery_settings.tabs.shipments'))
        ->assertDontSee(__('delivery_settings.tabs.hints'))
        ->assertDontSee(__('delivery_settings.tabs.journal'))
        ->assertSet('data.default_length_mm', '20')
        ->fillForm(['dimensions_enabled' => true, 'zones_enabled' => true, 'default_weight_g' => 300, 'default_length_mm' => '25.5'])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = app(DeliverySettings::class)->refresh();
    expect($settings->dimensions_enabled)->toBeTrue()->and($settings->zones_enabled)->toBeTrue()
        ->and($settings->default_weight_g)->toBe(300)->and($settings->default_length_mm)->toBe(255)
        ->and($settings->carriers_enabled)->toBeFalse()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::DeliverySettingsChanged->value)->count())->toBe(1);
});

it('opens the page only with the right and saves only with update (NF-127)', function (): void {
    $this->actingAs(User::factory()->manager()->create());
    $this->get(ManageDeliverySettings::getUrl())->assertForbidden();

    $this->actingAs(staffWith(['settings.delivery.view']));
    Livewire::test(ManageDeliverySettings::class)->assertOk()->fillForm(['zones_enabled' => true])->call('save');

    expect(app(DeliverySettings::class)->refresh()->zones_enabled)->toBeFalse();
});

it('grants the Manager the views and the shipments only (NF-127)', function (): void {
    $keys = ['delivery_zones.view', 'delivery_zones.create', 'delivery_zones.update', 'delivery_zones.delete', 'shipments.view', 'shipments.create', 'pickup_points.view', 'settings.delivery.view', 'settings.delivery.update'];

    foreach ($keys as $key) {
        expect(PermissionRegistry::exists($key))->toBeTrue($key)->and(PermissionRegistry::label($key))->not->toContain('roles.');
    }

    $manager = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')->where('roles.code', 'manager')->pluck('permission')->all();

    expect(array_values(array_intersect($keys, $manager)))->toEqualCanonicalizing(['delivery_zones.view', 'shipments.view', 'shipments.create', 'pickup_points.view'])
        ->and(array_values(array_intersect($keys, PermissionRegistry::managerDefaults())))->toEqualCanonicalizing(['delivery_zones.view', 'shipments.view', 'shipments.create', 'pickup_points.view']);
});

it('creates every table and column of the stage and a factory for every model (NF-134)', function (): void {
    foreach (['order_deliveries', 'delivery_zones', 'delivery_zone_places', 'delivery_zone_rates', 'pickup_points', 'delivery_cities', 'delivery_sync_runs', 'shipments', 'shipment_events', 'delivery_requests', 'delivery_counters'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }

    expect(Schema::hasColumns('products', ['weight_g', 'length_mm', 'width_mm', 'height_mm']))->toBeTrue()
        ->and(Schema::hasColumns('product_variants', ['weight_g', 'length_mm', 'width_mm', 'height_mm']))->toBeTrue()
        ->and(Schema::hasColumns('categories', ['default_weight_g', 'default_length_mm', 'default_width_mm', 'default_height_mm']))->toBeTrue()
        ->and(Schema::hasColumns('order_items', ['weight_g', 'length_mm', 'width_mm', 'height_mm']))->toBeTrue()
        ->and(Schema::hasColumns('customer_addresses', ['region_code', 'city', 'postal_code']))->toBeTrue()
        ->and(Schema::hasColumn('customers', 'last_pickup_point_id'))->toBeTrue();

    foreach ([DeliveryZone::class, DeliveryZonePlace::class, DeliveryZoneRate::class, OrderDelivery::class, PickupPoint::class, DeliveryCity::class, DeliverySyncRun::class, Shipment::class, ShipmentEvent::class, DeliveryRequest::class, DeliveryCounter::class] as $model) {
        $model::factory()->create();
        expect($model::query()->count())->toBeGreaterThan(0, $model);
    }
});

it('keeps money and state out of mass assignment (NF-134)', function (): void {
    expect((new OrderDelivery)->isFillable('carrier_price'))->toBeFalse()
        ->and((new OrderDelivery)->isFillable('price_source'))->toBeFalse()
        ->and((new OrderDelivery)->isFillable('price_confirmed'))->toBeFalse()
        ->and((new Shipment)->isFillable('state'))->toBeFalse()
        ->and((new Shipment)->isFillable('cod_amount'))->toBeFalse()
        ->and((new DeliveryZoneRate)->isFillable('price'))->toBeFalse();
});

it('rolls the stage back and forward (NF-134)', function (): void {
    $this->artisan('migrate:rollback', ['--step' => 6, '--force' => true])->assertSuccessful();
    expect(Schema::hasTable('shipments'))->toBeFalse()->and(Schema::hasColumn('products', 'weight_g'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'last_pickup_point_id'))->toBeFalse();

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    expect(Schema::hasTable('shipments'))->toBeTrue()->and(Schema::hasColumn('order_items', 'weight_g'))->toBeTrue();
});
