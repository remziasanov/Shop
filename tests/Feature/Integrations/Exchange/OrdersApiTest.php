<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\ApiJournalMode;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeRunState;
use App\Models\ApiRequest;
use App\Models\ExchangeRun;
use App\Models\Export;
use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangePositions;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Settings\GeneralSettings;
use App\Settings\IntegrationSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(fn () => $this->travelTo('2027-03-01 12:00:00'));
afterEach(fn () => cleanExchangeFolders());

/** @param  list<int>  $numbers */
function confirmedOrders(array $numbers): void
{
    DB::table('orders')->insert(array_map(fn (int $i): array => [
        'uuid' => (string) Str::uuid(), 'number' => 'Z-'.$i, 'type' => 'order', 'status' => 'confirmed', 'customer_name' => 'Ирина Уникальная', 'customer_phone' => '+79990002233',
        'delivery_price' => '0.00', 'consent_at' => now(), 'consent_ip' => '127.0.0.1', 'user_agent' => 'Pest', 'created_at' => now(), 'updated_at' => now()->addSeconds($i % 3),
    ], $numbers));
}

it('answers 404 while the API or the order export is off (API-01, IX-09)', function (array $api, array $exchange): void {
    apiOn($api);
    ordersOn($exchange);
    [, $token] = apiToken([ApiAbility::OrdersRead]);

    apiCall($this, 'GET', 'orders/export', $token)->assertNotFound();
})->with([
    'the API' => [['api_enabled' => false], []],
    'the exchange' => [[], ['exchange_enabled' => false]],
    'the export' => [[], ['exchange_orders_enabled' => false]],
]);

it('gives the file of up to 200 requests and continues by next_since (IX-09, API-05)', function (): void {
    apiOn();
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl]);
    [, $token] = apiToken([ApiAbility::OrdersRead]);
    confirmedOrders(range(1, 203));
    $this->travel(2)->minutes();

    apiCall($this, 'GET', 'orders/export', null)->assertStatus(401);
    [, $other] = apiToken([ApiAbility::StockRead]);
    apiCall($this, 'GET', 'orders/export', $other)->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

    $first = apiCall($this, 'GET', 'orders/export', $token)->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertHeader('X-Has-More', '1')->assertHeader('X-RateLimit-Limit', '60');
    expect($first->headers->get('Cache-Control'))->toContain('no-store')
        ->and($first->headers->get('Content-Disposition'))->toContain('.xml')
        ->and(commerceMlDocuments((string) $first->getContent()))->toHaveCount(200);

    $since = (string) $first->headers->get('X-Next-Since');
    $second = apiCall($this, 'GET', 'orders/export?since='.$since, $token)->assertOk()->assertHeader('X-Has-More', '0');
    $numbers = [...array_column(commerceMlDocuments((string) $first->getContent()), 'number'), ...array_column(commerceMlDocuments((string) $second->getContent()), 'number')];
    expect($numbers)->toHaveCount(203)->and(array_unique($numbers))->toHaveCount(203);

    // Nothing more: an empty, valid file and a position that does not go back.
    $third = apiCall($this, 'GET', 'orders/export?since='.$second->headers->get('X-Next-Since'), $token)->assertOk();
    expect(commerceMlDocuments((string) $third->getContent()))->toBe([]);

    // How far the API has been read is kept, and asking again from the start does not move it back.
    $reached = app(IntegrationSettings::class)->refresh()->exchange_orders_api_cursor;
    expect($reached)->not->toBeNull()
        ->and(app(IntegrationSettings::class)->exchange_orders_api_read_at)->toBe(now()->toIso8601String());
    apiCall($this, 'GET', 'orders/export?since=2020-01-01', $token)->assertOk();
    expect(app(IntegrationSettings::class)->refresh()->exchange_orders_api_cursor)->toBe($reached);
    ExchangeRun::query()->latest('id')->first()->delete();

    // The requests count as exported, the position of the schedule stays, no file is kept.
    expect(Order::query()->whereNull('exchange_exported_at')->count())->toBe(0)
        ->and(app(IntegrationSettings::class)->refresh()->exchange_orders_cursor)->toBeNull()
        ->and(Export::query()->count())->toBe(0)
        ->and(ExchangeRun::query()->where('message_key', 'integrations.exchange.orders.run.api')->pluck('rows')->all())->toBe([200, 3, 0])
        ->and(ExchangeRun::query()->latest('id')->first()->state)->toBe(ExchangeRunState::Unchanged)
        ->and(glob(exchangeTestRoot().'/.tmp/*'))->toBe([])
        ->and(ApiRequest::query()->where('status', 200)->count())->toBe(0);
});

it('gives Excel on request, takes a date as since and reports bad parameters as JSON (IX-09, API-11)', function (): void {
    apiOn(['api_journal' => ApiJournalMode::All]);
    ordersOn();
    [, $token] = apiToken([ApiAbility::OrdersRead]);
    confirmedOrders([1, 2]);
    $this->travel(2)->minutes();

    $all = apiCall($this, 'GET', 'orders/export?format=xlsx&since=2027-03-01T11:00:00', $token)->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
    file_put_contents($path, $all->getContent());
    expect(array_column(array_slice(xlsxRows($path), 1), 0))->toBe(['Z-1', 'Z-2'])
        ->and(ApiRequest::query()->where('route', 'api.orders.export')->sole()->items)->toBe(2);
    unlink($path);

    expect(commerceMlDocuments((string) apiCall($this, 'GET', 'orders/export?format=commerceml&since=2027-03-02', $token)->assertOk()->getContent()))->toBe([]);
    apiCall($this, 'GET', 'orders/export?format=csv', $token)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => ['format']]]);
    apiCall($this, 'GET', 'orders/export?since=yesterday', $token)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['since']]]);
});

it('gives contacts only with the ability, the switch and the policy flag (IX-09, NF-178)', function (array $abilities, bool $switch, bool $ack, bool $shown): void {
    apiOn();
    ordersOn(['exchange_orders_format' => ExchangeOrdersFormat::CommerceMl, 'exchange_orders_contacts' => $switch, 'integrations_policy_ack' => $ack]);
    [, $token] = apiToken($abilities);
    confirmedOrders([1]);
    $this->travel(2)->minutes();

    $body = (string) apiCall($this, 'GET', 'orders/export', $token)->assertOk()->getContent();

    $shown ? expect($body)->toContain('Уникальная', '+79990002233') : expect($body)->not->toContain('Уникальная')->not->toContain('9990002233');
})->with([
    'all three' => [[ApiAbility::OrdersRead, ApiAbility::OrdersContacts], true, true, true],
    'no ability' => [[ApiAbility::OrdersRead], true, true, false],
    'no switch' => [[ApiAbility::OrdersRead, ApiAbility::OrdersContacts], false, true, false],
    'no flag' => [[ApiAbility::OrdersRead, ApiAbility::OrdersContacts], true, false, false],
]);

it('moves the position without writing back the settings it did not change (IX-09)', function (): void {
    apiOn();
    ordersOn();
    [, $token] = apiToken([ApiAbility::OrdersRead]);
    confirmedOrders([1]);
    $this->travel(2)->minutes();
    $armed = false;
    $changed = false;
    // An administrator saves another setting of the group right after the position was read.
    DB::listen(function (QueryExecuted $query) use (&$armed, &$changed): void {
        $armed = $armed || str_starts_with(str_replace('`', '"', $query->sql), 'update "orders"');

        if ($armed && ! $changed && str_starts_with($query->sql, 'select') && preg_match('/from .settings./', $query->sql) === 1) {
            $changed = true;
            DB::table('settings')->where('group', 'integrations')->where('name', 'integrations_policy_ack')->update(['payload' => 'true']);
        }
    });

    apiCall($this, 'GET', 'orders/export', $token)->assertOk();

    app()->forgetInstance(IntegrationSettings::class);
    $settings = app(IntegrationSettings::class)->refresh();
    expect($changed)->toBeTrue()
        ->and(DB::table('settings')->where('group', 'integrations')->where('name', 'integrations_policy_ack')->value('payload'))->toBe('true')
        ->and($settings->exchange_orders_api_cursor)->not->toBeNull()
        ->and($settings->exchange_orders_api_read_at)->not->toBeNull();
});

it('replaces only its own cached settings when the position moves (IX-09)', function (): void {
    apiOn();
    ordersOn();
    [, $token] = apiToken([ApiAbility::OrdersRead]);
    confirmedOrders([1]);
    $this->travel(2)->minutes();
    app(GeneralSettings::class)->toArray();
    $general = 'settings.'.GeneralSettings::class;
    expect(Cache::has($general))->toBeTrue();

    apiCall($this, 'GET', 'orders/export', $token)->assertOk();

    expect(Cache::has($general))->toBeTrue()
        ->and(unserialize(Cache::get('settings.'.IntegrationSettings::class))->exchange_orders_api_cursor)->not->toBeNull();
});

it('keeps the positions of the export through a save of the settings read before they moved (IX-09)', function (): void {
    apiOn();
    ordersOn();
    $stale = app(IntegrationSettings::class)->refresh();
    expect($stale->exchange_orders_api_cursor)->toBeNull();
    // The program moves the positions behind the back of the loaded object.
    $moved = ['exchange_orders_api_cursor' => '["2027-03-01 11:00:00",5]', 'exchange_orders_api_read_at' => '"2027-03-01T11:00:00+00:00"', 'exchange_orders_cursor' => '["2027-03-01 10:00:00",3]'];

    foreach ($moved as $name => $payload) {
        DB::table('settings')->where('group', 'integrations')->where('name', $name)->update(['payload' => $payload]);
    }

    app(IntegrationSettingsWriter::class)->save(User::factory()->admin()->create(), ['exchange_orders_keep' => 7]);

    foreach ($moved as $name => $payload) {
        expect(json_decode((string) DB::table('settings')->where('group', 'integrations')->where('name', $name)->value('payload'), true))->toBe(json_decode($payload, true), $name);
    }

    expect(app(IntegrationSettings::class)->refresh()->exchange_orders_keep)->toBe(7);
});

it('moves the position of the schedule without undoing what an administrator saved (IX-09)', function (): void {
    ordersOn();
    $stale = app(IntegrationSettings::class)->refresh();
    DB::table('settings')->where('group', 'integrations')->where('name', 'integrations_policy_ack')->update(['payload' => 'true']);

    app(ExchangePositions::class)->move(fn (): array => ['exchange_orders_cursor' => ['2027-03-01 10:00:00', 3]]);

    expect($stale->integrations_policy_ack)->toBeTrue()
        ->and($stale->exchange_orders_cursor)->toBe(['2027-03-01 10:00:00', 3])
        ->and(DB::table('settings')->where('group', 'integrations')->where('name', 'integrations_policy_ack')->value('payload'))->toBe('true');
});
