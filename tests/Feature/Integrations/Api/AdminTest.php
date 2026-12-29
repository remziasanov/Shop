<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Filament\Resources\Api\ApiRequests\ApiRequestResource;
use App\Filament\Resources\Api\ApiRequests\Pages\ListApiRequests;
use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Filament\Resources\Api\ApiTokens\Pages\ApiConnectGuide;
use App\Filament\Resources\Api\ApiTokens\Pages\CreateApiToken;
use App\Filament\Resources\Api\ApiTokens\Pages\EditApiToken;
use App\Filament\Resources\Api\ApiTokens\Pages\ListApiTokens;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\Integrations\Api\ApiTokens;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as Router;
use Livewire\Livewire;

beforeEach(function (): void {
    apiOn();
});

function apiAdmin(): User
{
    $admin = User::factory()->admin()->create();
    test()->actingAs($admin);

    return $admin;
}

it('hides the section until the API was switched on once and marks it when off (WH-01, NF-173)', function (): void {
    apiAdmin();
    apiOn(['api_enabled' => false, 'api_seen' => false]);
    expect(ApiTokenResource::canViewAny())->toBeFalse()->and(ApiRequestResource::canViewAny())->toBeFalse();

    foreach (['/admin/api-tokens', '/admin/api-tokens/create', '/admin/api-tokens/guide', '/admin/api-journal'] as $url) {
        $this->get($url)->assertForbidden();
    }

    $this->get('/admin')->assertDontSee('/admin/api-tokens')->assertDontSee('/admin/api-journal');

    apiOn(['api_enabled' => false]);
    expect(ApiTokenResource::getNavigationBadge())->toBe('Выключено');
    $this->get('/admin/api-tokens')->assertOk()->assertSee('API выключен');

    apiOn();
    expect(ApiTokenResource::getNavigationBadge())->toBeNull();
});

it('puts the tokens and the journal into the menu (API-13)', function (): void {
    apiAdmin();

    $this->get('/admin')->assertSee('/admin/api-tokens')->assertSee('/admin/api-journal');
});

it('reads with api_tokens.view and changes with api_tokens.manage only (API-13, NF-174)', function (): void {
    [$token] = apiToken();
    $viewer = staffWith(['api_tokens.view']);
    $manager = User::factory()->manager()->create();

    foreach (['index', 'guide'] as $page) {
        $this->actingAs($manager)->get(ApiTokenResource::getUrl($page))->assertForbidden();
        $this->actingAs($viewer)->get(ApiTokenResource::getUrl($page))->assertOk();
    }

    $this->actingAs($manager)->get(ApiRequestResource::getUrl('index'))->assertForbidden();
    $this->actingAs($viewer)->get(ApiRequestResource::getUrl('index'))->assertOk();
    $this->actingAs($viewer)->get(ApiTokenResource::getUrl('create'))->assertForbidden();
    $this->actingAs($viewer)->get(ApiTokenResource::getUrl('edit', ['record' => $token]))->assertForbidden();

    expect(Gate::forUser($viewer)->allows('update', $token))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('revoke', $token))->toBeFalse();
    Livewire::actingAs($viewer)->test(ListApiTokens::class)->assertTableActionHidden('revoke', $token);
});

it('shows the token once after creating, never in the Livewire state or the logs (API-02, NF-177)', function (): void {
    apiAdmin();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });

    $component = Livewire::test(CreateApiToken::class)
        ->fillForm(['name' => 'Склад', 'abilities' => ['stock.read', 'stock.write'], 'days' => 90, 'allowed_ips' => ['203.0.113.0/24']])
        ->call('create')
        ->assertHasNoFormErrors();
    $token = ApiToken::query()->sole();
    expect($token->allowed_ips)->toBe(['203.0.113.0/24'])->and($token->expires_at->toDateString())->toBe(now()->addDays(90)->toDateString());

    $edit = $this->get(ApiTokenResource::getUrl('edit', ['record' => $token]))->assertOk();
    expect(preg_match('/shp_[A-Za-z0-9]{40}/', (string) $edit->getContent(), $match))->toBe(1);
    $value = $match[0];
    expect(hash('sha256', $value))->toBe($token->token_hash);

    $reload = $this->get(ApiTokenResource::getUrl('edit', ['record' => $token]))->assertOk()->assertDontSee($value);
    preg_match_all('/wire:snapshot="([^"]*)"/', (string) $edit->getContent().$reload->getContent(), $snapshots);
    expect(implode('', $snapshots[1]))->not->toContain($value)
        ->and(json_encode($component->snapshot))->not->toContain($value)
        ->and(implode('', $logged))->not->toContain($value)
        ->and(json_encode(DB::table('admin_audit_log')->get()))->not->toContain($value);

    Livewire::test(ListApiTokens::class)->assertSee(substr($value, 0, 8))->assertDontSee($value)->assertSee('Действует');
});

it('offers only the abilities the staff member may grant and refuses a forged one (RB-08)', function (): void {
    $staff = staffWith(['api_tokens.view', 'api_tokens.manage', 'orders.view']);
    $this->actingAs($staff);

    expect(array_keys(ApiTokenResource::abilityOptions(null)))->toBe(['orders.read']);

    $component = Livewire::test(CreateApiToken::class)
        ->fillForm(['name' => 'x', 'abilities' => ['orders.read', 'orders.contacts']])
        ->call('create');
    expect($component->errors()->keys())->toContain('data.abilities.1')
        ->and(ApiToken::query()->count())->toBe(0);
});

it('disables the contacts right in the form while the policy flag is off, except for a token that has it (NF-178)', function (): void {
    apiAdmin();
    apiOn(['integrations_policy_ack' => false]);
    [$plain] = apiToken([ApiAbility::OrdersRead]);
    [$holder] = apiToken([ApiAbility::OrdersRead, ApiAbility::OrdersContacts]);
    $hint = __('api.errors.token_contacts_policy');

    expect(ApiTokenResource::contactsLocked('orders.contacts', null))->toBeTrue()
        ->and(ApiTokenResource::contactsLocked('orders.contacts', $plain))->toBeTrue()
        ->and(ApiTokenResource::contactsLocked('orders.contacts', $holder))->toBeFalse()
        ->and(ApiTokenResource::contactsLocked('orders.read', null))->toBeFalse();

    Livewire::test(CreateApiToken::class)->assertSee($hint)
        ->fillForm(['name' => 'x', 'abilities' => ['orders.read', 'orders.contacts']])
        ->call('create')
        ->assertHasFormErrors();
    expect(ApiToken::query()->count())->toBe(2);

    Livewire::test(EditApiToken::class, ['record' => $holder->getRouteKey()])->assertDontSee($hint)
        ->fillForm(['name' => 'kept'])->call('save')->assertHasNoFormErrors();
    expect($holder->refresh()->name)->toBe('kept')->and($holder->abilities)->toBe(['orders.read', 'orders.contacts']);

    apiOn(['integrations_policy_ack' => true]);
    Livewire::test(CreateApiToken::class)->assertDontSee($hint)
        ->fillForm(['name' => 'x', 'abilities' => ['orders.read', 'orders.contacts']])
        ->call('create')
        ->assertHasNoFormErrors();
    expect(ApiToken::query()->count())->toBe(3);
});

it('says the limit of active tokens clearly (API-02)', function (): void {
    apiAdmin();

    foreach (range(1, ApiTokens::MAX_ACTIVE) as $i) {
        apiToken();
    }

    Livewire::test(CreateApiToken::class)
        ->fillForm(['name' => 'one more', 'abilities' => ['stock.read']])
        ->call('create')
        ->assertNotified(__('api.errors.token_limit', ['limit' => ApiTokens::MAX_ACTIVE]));
    expect(ApiToken::query()->count())->toBe(ApiTokens::MAX_ACTIVE);
    Livewire::test(ListApiTokens::class)->assertSee('10 из 10');
});

it('edits and revokes from the admin pages (API-13)', function (): void {
    $admin = apiAdmin();
    [$token, $plain] = apiToken([ApiAbility::StockRead]);

    Livewire::test(EditApiToken::class, ['record' => $token->getRouteKey()])
        ->assertFormSet(['name' => 'Склад', 'abilities' => ['stock.read']])
        ->fillForm(['name' => 'Новый', 'abilities' => ['stock.read', 'stock.write'], 'allowed_ips' => ['198.51.100.7']])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($token->refresh()->name)->toBe('Новый')->and($token->abilities)->toBe(['stock.read', 'stock.write'])->and($token->allowed_ips)->toBe(['198.51.100.7']);

    Livewire::test(EditApiToken::class, ['record' => $token->getRouteKey()])
        ->fillForm(['allowed_ips' => ['not-an-ip']])
        ->call('save')
        ->assertNotified();

    Livewire::test(ListApiTokens::class)->callTableAction('revoke', $token)->assertNotified();
    expect($token->refresh()->revoked_at)->not->toBeNull();
    apiCall($this, 'GET', 'ping', $plain, null, [], '198.51.100.7')->assertStatus(401);
    Livewire::test(ListApiTokens::class)->assertSee('Отозван')->assertTableActionHidden('revoke', $token);
    $this->get(ApiTokenResource::getUrl('edit', ['record' => $token]))->assertForbidden();

    [$other] = apiToken();
    Livewire::test(EditApiToken::class, ['record' => $other->getRouteKey()])->callAction('revoke');
    expect($other->refresh()->revoked_at)->not->toBeNull()->and($admin->exists)->toBeTrue();
});

it('shows the state of each token (API-13)', function (): void {
    [$active] = apiToken(null, ['expires_at' => null]);
    [$soon] = apiToken(null, ['expires_at' => now()->addDays(10)]);
    [$expired] = apiToken(null, ['expires_at' => now()->subDay()]);
    [$revoked] = apiToken(null, ['revoked_at' => now()]);

    expect(array_map(ApiTokenResource::stateOf(...), [$active, $soon, $expired, $revoked]))->toBe(['active', 'soon', 'expired', 'revoked']);
});

it('lists the journal with filters by token, status class, route and date (API-12)', function (): void {
    apiAdmin();
    [$token] = apiToken();
    $ok = ApiRequest::factory()->create(['api_token_id' => $token->id, 'route' => 'api.stock.update', 'method' => 'PUT', 'status' => 200, 'items' => 40, 'changed' => 38, 'created_at' => now()->subDays(3)]);
    $refused = ApiRequest::factory()->create(['api_token_id' => null, 'route' => 'api.ping', 'status' => 401, 'created_at' => now()]);
    $broken = ApiRequest::factory()->create(['api_token_id' => $token->id, 'route' => 'api.orders.index', 'status' => 500, 'created_at' => now()]);

    Livewire::test(ListApiRequests::class)
        ->assertCanSeeTableRecords([$ok, $refused, $broken])
        ->filterTable('api_token_id', $token->id)->assertCanSeeTableRecords([$ok, $broken])->assertCanNotSeeTableRecords([$refused])
        ->resetTableFilters()
        ->filterTable('status_class', 4)->assertCanSeeTableRecords([$refused])->assertCanNotSeeTableRecords([$ok, $broken])
        ->resetTableFilters()
        ->filterTable('route', 'api.stock.update')->assertCanSeeTableRecords([$ok])->assertCanNotSeeTableRecords([$refused, $broken])
        ->resetTableFilters()
        ->filterTable('period', ['from' => now()->subDay()->toDateString()])->assertCanSeeTableRecords([$refused, $broken])->assertCanNotSeeTableRecords([$ok]);
});

it('shows a curl example for every route of routes/api.php, with a placeholder token (API-13)', function (): void {
    apiAdmin();
    [, $plain] = apiToken();
    config(['app.url' => 'https://shop.example.test/']);

    $examples = (new ApiConnectGuide)->examples();
    $curl = implode("\n", array_column($examples, 'curl'));
    $routes = collect(Router::getRoutes()->getRoutes())->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'));

    expect($routes)->toHaveCount(count($examples))->and($curl)->not->toContain($plain)->toContain('Authorization: Bearer shp_…');

    foreach ($routes as $route) {
        $path = preg_quote('https://shop.example.test/'.$route->uri(), '#');
        $path = str_replace(preg_quote('{number}', '#'), '[A-Z0-9-]+', $path);
        $method = in_array('PUT', $route->methods(), true) ? 'curl -X PUT ' : 'curl -H ';
        $matching = array_filter(array_column($examples, 'curl'), fn (string $c): bool => str_starts_with($c, $method) && preg_match('#'.$path.'(\?|")#', $c) === 1);

        expect($matching)->toHaveCount(1, $route->uri());
    }

    $this->get(ApiTokenResource::getUrl('guide'))->assertOk()
        ->assertSee('docs/api/openapi.yaml')->assertSee('Idempotency-Key')->assertDontSee($plain);
});

it('describes exactly the routes of the API in docs/api/openapi.yaml (NF-182)', function (): void {
    $yaml = (string) file_get_contents(base_path('docs/api/openapi.yaml'));
    $described = [];
    $path = null;

    foreach (explode("\n", $yaml) as $line) {
        if (preg_match('#\A  (/\S*):\s*\z#', $line, $match) === 1) {
            $path = $match[1];
        } elseif (preg_match('/\A    (get|put|post|patch|delete):\s*\z/', $line, $match) === 1) {
            $described[] = strtoupper($match[1]).' '.$path;
        } elseif ($line !== '' && $line[0] !== ' ') {
            $path = null;
        }
    }

    $routes = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'))
        ->map(fn (Route $route): string => $route->methods()[0].' /'.substr($route->uri(), strlen('api/v1/')))
        ->values()->all();

    sort($described);
    sort($routes);
    expect($described)->toBe($routes)->and($yaml)->toStartWith('openapi: 3.0');
});
