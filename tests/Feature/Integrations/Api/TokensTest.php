<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\AuditAction;
use App\Models\AdminAuditEntry;
use App\Models\ApiToken;
use App\Services\Integrations\Api\ApiTokens;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    apiOn();
    $this->staff = staffWith(['api_tokens.manage', 'orders.view', 'customers.view', 'products.view', 'products.update']);
});

it('creates a token once: only its hash is stored and the journal has no value (API-02, API-12)', function (): void {
    $this->travelTo('2027-02-01 10:00:00');

    [$token, $plain] = app(ApiTokens::class)->create($this->staff, ['name' => ' Склад ', 'abilities' => ['stock.write', 'stock.read']]);

    expect($plain)->toMatch('/\Ashp_[A-Za-z0-9]{40}\z/')
        ->and($token->name)->toBe('Склад')
        ->and($token->token_prefix)->toBe(substr($plain, 0, 8))
        ->and($token->token_hash)->toBe(hash('sha256', $plain))
        ->and($token->abilities)->toBe(['stock.read', 'stock.write'])
        ->and($token->expires_at->toDateString())->toBe('2028-02-01')
        ->and($token->created_by_user_id)->toBe($this->staff->id)
        ->and(json_encode(ApiToken::query()->get()->makeVisible('token_hash')))->not->toContain($plain);

    $entry = AdminAuditEntry::query()->where('action', AuditAction::ApiTokenCreated->value)->sole();
    expect($entry->data)->toEqual(['name' => 'Склад', 'abilities' => ['stock.read', 'stock.write']])
        ->and(json_encode($entry->toArray()))->not->toContain($plain);

    apiCall($this, 'GET', 'ping', $plain)->assertOk();
});

it('takes the term from the setting or the chosen days, 0 meaning none (API-02)', function (): void {
    $this->travelTo('2027-02-01 10:00:00');
    apiOn(['api_token_days' => 30]);
    $service = app(ApiTokens::class);

    [$default] = $service->create($this->staff, ['name' => 'a', 'abilities' => ['stock.read']]);
    [$chosen] = $service->create($this->staff, ['name' => 'b', 'abilities' => ['stock.read'], 'days' => 90]);
    [$endless] = $service->create($this->staff, ['name' => 'c', 'abilities' => ['stock.read'], 'days' => 0]);

    expect($default->expires_at->toDateString())->toBe('2027-03-03')
        ->and($chosen->expires_at->toDateString())->toBe('2027-05-02')
        ->and($endless->expires_at)->toBeNull();
    expect(fn () => $service->create($this->staff, ['name' => 'd', 'abilities' => ['stock.read'], 'days' => 31]))->toThrow(ValidationException::class);
});

it('grants an ability only with the matching staff right and api_tokens.manage (RB-08, API-04)', function (ApiAbility $ability): void {
    $needed = ApiTokens::staffPermission($ability);
    $abilities = $ability === ApiAbility::OrdersContacts ? ['orders.read', 'orders.contacts'] : [$ability->value];
    $rights = array_values(array_diff(['api_tokens.manage', 'orders.view', 'customers.view', 'products.view', 'products.update'], [$needed]));

    expect(fn () => app(ApiTokens::class)->create(staffWith($rights), ['name' => 'a', 'abilities' => $abilities]))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ApiTokens::class)->create(staffWith([$needed, 'orders.view']), ['name' => 'a', 'abilities' => $abilities]))->toThrow(AuthorizationException::class)
        ->and(ApiToken::query()->count())->toBe(0);
})->with(ApiAbility::cases());

it('lists the abilities a staff member may give', function (): void {
    expect(app(ApiTokens::class)->grantableAbilities(staffWith(['api_tokens.manage', 'products.view'])))->toBe([ApiAbility::StockRead, ApiAbility::PricesRead])
        ->and(app(ApiTokens::class)->grantableAbilities(staffWith(['products.view'])))->toBe([]);
});

it('refuses a token without abilities, contacts alone, bad addresses and the eleventh active token (API-02, API-04)', function (): void {
    $service = app(ApiTokens::class);
    $make = fn (array $data) => $service->create($this->staff, $data + ['name' => 'a', 'abilities' => ['stock.read']]);

    foreach ([
        ['abilities' => []],
        ['abilities' => ['nope']],
        ['abilities' => ['orders.contacts']],
        ['name' => ''],
        ['allowed_ips' => ['300.1.1.1']],
        ['allowed_ips' => ['10.0.0.0/33']],
        ['allowed_ips' => ['2001:db8::/129']],
        ['allowed_ips' => array_map(fn (int $i): string => '10.0.0.'.$i, range(1, 21))],
    ] as $data) {
        expect(fn () => $make($data))->toThrow(ValidationException::class);
    }

    [$token] = $make(['allowed_ips' => ['10.0.0.1', ' 2001:db8::/64 ', '']]);
    expect($token->allowed_ips)->toBe(['10.0.0.1', '2001:db8::/64']);

    foreach (range(2, ApiTokens::MAX_ACTIVE) as $i) {
        $make([]);
    }

    expect(fn () => $make([]))->toThrow(ValidationException::class);
    ApiToken::query()->whereKey($token->id)->update(['revoked_at' => now()]);
    $make([]);
});

it('changes and revokes a token with the same checks; a revoked token is gone at once (API-02)', function (): void {
    $service = app(ApiTokens::class);
    [$token, $plain] = $service->create($this->staff, ['name' => 'a', 'abilities' => ['stock.write']]);

    expect(fn () => $service->update(staffWith(['api_tokens.manage']), $token, ['name' => 'b']))->toThrow(AuthorizationException::class);
    $service->update($this->staff, $token, ['name' => 'b', 'abilities' => ['prices.read'], 'allowed_ips' => ['203.0.113.7']]);
    expect($token->fresh()->only(['name', 'abilities', 'allowed_ips']))->toBe(['name' => 'b', 'abilities' => ['prices.read'], 'allowed_ips' => ['203.0.113.7']]);

    apiCall($this, 'GET', 'prices', $plain)->assertOk();
    expect(fn () => $service->revoke(staffWith(['orders.view']), $token))->toThrow(AuthorizationException::class);
    $service->revoke($this->staff, $token);

    apiCall($this, 'GET', 'prices', $plain)->assertStatus(401);
    expect(fn () => $service->update($this->staff, $token, ['name' => 'c']))->toThrow(ValidationException::class)
        ->and(AdminAuditEntry::query()->pluck('action')->all())->toContain(AuditAction::ApiTokenUpdated->value, AuditAction::ApiTokenRevoked->value);
});

it('keeps orders.contacts only when the stored token still holds it, not the copy the form was opened with (NF-178)', function (): void {
    apiOn(['integrations_policy_ack' => false]);
    $service = app(ApiTokens::class);
    [$token] = apiToken([ApiAbility::OrdersRead, ApiAbility::OrdersContacts]);
    $opened = ApiToken::query()->findOrFail($token->id);

    // Another employee takes the right away while the form is open.
    $token->forceFill(['abilities' => ['orders.read']])->save();

    expect(fn () => $service->update($this->staff, $opened, ['abilities' => ['orders.read', 'orders.contacts']]))
        ->toThrow(ValidationException::class, __('api.errors.token_contacts_policy'))
        ->and(ApiToken::query()->findOrFail($token->id)->abilities)->toBe(['orders.read']);
});

it('grants orders.contacts only with the policy flag, keeping one already held (NF-178, API-04)', function (): void {
    apiOn(['integrations_policy_ack' => false]);
    $service = app(ApiTokens::class);
    $contacts = ['orders.read', 'orders.contacts'];
    $message = __('api.errors.token_contacts_policy');

    expect(fn () => $service->create($this->staff, ['name' => 'a', 'abilities' => $contacts]))->toThrow(ValidationException::class, $message)
        ->and(ApiToken::query()->count())->toBe(0);

    [$token] = $service->create($this->staff, ['name' => 'a', 'abilities' => ['orders.read']]);
    expect(fn () => $service->update($this->staff, $token, ['abilities' => $contacts]))->toThrow(ValidationException::class, $message)
        ->and($token->fresh()->abilities)->toBe(['orders.read']);

    apiOn(['integrations_policy_ack' => true]);
    $service->update($this->staff, $token, ['abilities' => $contacts]);
    [$created] = $service->create($this->staff, ['name' => 'b', 'abilities' => $contacts]);
    expect($token->fresh()->abilities)->toBe($contacts)->and($created->abilities)->toBe($contacts);

    // Every switching on is an entry of the action journal that names the ability.
    $entries = AdminAuditEntry::query()->orderBy('id')->get()->filter(fn (AdminAuditEntry $entry): bool => in_array('orders.contacts', $entry->data['abilities'] ?? [], true));
    expect($entries->pluck('action')->values()->all())->toBe([AuditAction::ApiTokenUpdated->value, AuditAction::ApiTokenCreated->value]);

    apiOn(['integrations_policy_ack' => false]);
    $service->update($this->staff, $token, ['name' => 'renamed']);
    expect($token->fresh()->abilities)->toBe($contacts)->and($token->fresh()->name)->toBe('renamed');
});
