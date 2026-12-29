<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Resources\Webhooks\WebhookDeliveries\Pages\ListWebhookDeliveries;
use App\Filament\Resources\Webhooks\WebhookDeliveries\WebhookDeliveryResource;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\CreateWebhookEndpoint;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\EditWebhookEndpoint;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\ListWebhookEndpoints;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Jobs\SendWebhookAlert;
use App\Models\AdminAuditEntry;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks\WebhookBreaker;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Integrations\Webhooks\WebhookHealth;
use App\Settings\NotificationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    webhooksOn();
});

const WEBHOOK_URL = 'https://hooks.example.com/secret-path?key=topsecret';

it('keeps the address and the secret encrypted and out of the journal (WH-02, NF-177)', function (): void {
    $admin = User::factory()->admin()->create();
    [$endpoint, $secret] = app(WebhookEndpoints::class)->create($admin, ['name' => 'Учёт', 'url' => WEBHOOK_URL, 'events' => ['order.created'], 'request_types' => ['order']]);

    $row = json_encode(DB::table('webhook_endpoints')->get());
    $journal = json_encode(AdminAuditEntry::query()->get(), JSON_UNESCAPED_UNICODE);

    expect($secret)->toStartWith('whsec_')
        ->and($row)->not->toContain($secret)->not->toContain('topsecret')
        ->and($journal)->not->toContain($secret)->not->toContain('topsecret')
        ->and($endpoint->url_host)->toBe('hooks.example.com')
        ->and($endpoint->toArray())->not->toHaveKeys(['url', 'secret'])
        ->and(AdminAuditEntry::query()->pluck('action')->all())->toContain(AuditAction::WebhookCreated->value);
});

it('limits the number of addresses and validates the form (WH-02, WH-06)', function (): void {
    $admin = User::factory()->admin()->create();
    $data = ['name' => 'x', 'url' => WEBHOOK_URL, 'events' => ['order.created'], 'request_types' => ['order']];

    foreach (range(1, WebhookEndpoints::LIMIT) as $i) {
        app(WebhookEndpoints::class)->create($admin, $data);
    }

    expect(fn () => app(WebhookEndpoints::class)->create($admin, $data))->toThrow(ValidationException::class)
        ->and(fn () => app(WebhookEndpoints::class)->update($admin, WebhookEndpoint::query()->first(), ['events' => ['ping']]))->toThrow(ValidationException::class);
});

it('refuses every action without webhooks.manage, in the service and in the policies (RB-11, NF-174)', function (): void {
    $viewer = staffWith(['webhooks.view']);
    $manager = User::factory()->manager()->create();
    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);
    $service = app(WebhookEndpoints::class);

    foreach ([$viewer, $manager] as $user) {
        expect(fn () => $service->create($user, ['name' => 'x', 'url' => WEBHOOK_URL, 'events' => ['order.created'], 'request_types' => ['order']]))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->update($user, $endpoint, []))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->rotateSecret($user, $endpoint))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->setContacts($user, $endpoint, true))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->delete($user, $endpoint))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->test($user, $endpoint))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->resend($user, $delivery))->toThrow(AuthorizationException::class)
            ->and(Gate::forUser($user)->allows('update', $endpoint))->toBeFalse()
            ->and(Gate::forUser($user)->allows('viewPayload', $delivery))->toBeFalse();
    }

    expect(Gate::forUser($viewer)->allows('viewAny', WebhookEndpoint::class))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('viewAny', WebhookEndpoint::class))->toBeFalse();

    $this->actingAs($manager)->get(WebhookEndpointResource::getUrl('index'))->assertForbidden();
    $this->actingAs($viewer)->get(WebhookEndpointResource::getUrl('index'))->assertOk();
    $this->actingAs($viewer)->get(WebhookEndpointResource::getUrl('edit', ['record' => $endpoint]))->assertForbidden();
});

it('hides the section until webhooks were switched on once and marks it when off (WH-01, WH-11)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    webhooksOn(['webhooks_enabled' => false, 'webhooks_seen' => false]);
    expect(WebhookEndpointResource::canViewAny())->toBeFalse()->and(WebhookDeliveryResource::canViewAny())->toBeFalse();
    $this->get('/admin/webhooks')->assertForbidden();

    webhooksOn(['webhooks_enabled' => false]);
    expect(WebhookEndpointResource::canViewAny())->toBeTrue()
        ->and(WebhookEndpointResource::getNavigationBadge())->toBe('Выключено');
    $this->get('/admin/webhooks')->assertOk()->assertSee('Вебхуки выключены');

    webhooksOn();
    expect(WebhookEndpointResource::getNavigationBadge())->toBeNull();
});

it('shows the secret once after creating, never in the Livewire state (WH-05, NF-177)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $component = Livewire::test(CreateWebhookEndpoint::class)
        ->fillForm(['name' => 'Учёт', 'url' => WEBHOOK_URL, 'events' => ['order.created'], 'request_types' => ['order']])
        ->call('create')
        ->assertHasNoFormErrors();
    $endpoint = WebhookEndpoint::query()->sole();
    $secret = $endpoint->credentials()[1][0];
    expect(json_encode($component->snapshot))->not->toContain($secret);

    $edit = $this->get(WebhookEndpointResource::getUrl('edit', ['record' => $endpoint]))->assertOk()->assertSee($secret);
    $this->get(WebhookEndpointResource::getUrl('edit', ['record' => $endpoint]))->assertOk()->assertDontSee($secret);
    preg_match_all('/wire:snapshot="([^"]*)"/', (string) $edit->getContent(), $snapshots);
    expect(implode('', $snapshots[1]))->not->toContain($secret);

    // The list never shows the address, only its host.
    Livewire::test(ListWebhookEndpoints::class)->assertSee('hooks.example.com')->assertDontSee('topsecret');
});

it('edits, tests and deletes from the admin pages (WH-11)', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    $this->actingAs(User::factory()->admin()->create());
    $endpoint = webhookEndpoint();

    Livewire::test(EditWebhookEndpoint::class, ['record' => $endpoint->getRouteKey()])
        ->assertFormSet(['url' => 'https://hooks.example.com/shop'])
        ->fillForm(['name' => 'Новое имя'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->callAction('test')
        ->assertNotified();

    expect($endpoint->refresh()->name)->toBe('Новое имя')
        ->and(WebhookDelivery::query()->sole()->status)->toBe(WebhookDeliveryStatus::Sent)
        ->and(WebhookDelivery::query()->sole()->event)->toBe(WebhookEvent::Ping);
    Http::assertSent(fn (Request $request): bool => $request->header('X-Shop-Event')[0] === 'ping');

    Livewire::test(EditWebhookEndpoint::class, ['record' => $endpoint->getRouteKey()])->callAction('delete');
    expect(WebhookEndpoint::query()->count())->toBe(0)->and(WebhookDelivery::query()->count())->toBe(0);
});

it('switches contacts on only with the policy flag, with a journal entry (WH-04, NF-178)', function (): void {
    $admin = User::factory()->admin()->create();
    $endpoint = webhookEndpoint();

    expect(fn () => app(WebhookEndpoints::class)->setContacts($admin, $endpoint, true))->toThrow(ValidationException::class);

    webhooksOn(['integrations_policy_ack' => true]);
    app(WebhookEndpoints::class)->setContacts($admin, $endpoint, true);

    expect($endpoint->refresh()->with_contacts)->toBeTrue()
        ->and(AdminAuditEntry::query()->pluck('action')->all())->toContain(AuditAction::WebhookContactsEnabled->value);
});

it('sends a resend as a new message with the current figures of the order (WH-11)', function (): void {
    $admin = User::factory()->admin()->create();
    $endpoint = webhookEndpoint();
    $order = newOrder();
    $old = pendingDelivery($endpoint, ['event' => WebhookEvent::OrderCreated, 'subject_type' => 'order', 'subject_id' => $order->id, 'payload' => null, 'status' => WebhookDeliveryStatus::Dead]);
    $order->forceFill(['total' => '999.00'])->save();

    $new = app(WebhookEndpoints::class)->resend($admin, $old);

    expect($new->id)->not->toBe($old->id)->and($new->event_uuid)->not->toBe($old->event_uuid)
        ->and(json_decode((string) $new->payload, true)['data']['totals']['total'])->toBe('999.00');

    $this->actingAs($admin);
    Livewire::test(ListWebhookDeliveries::class)->assertCanSeeTableRecords([$old, $new]);
});

it('sends HTTP from the webhook sender and the exchange fetcher only, in the integrations namespace (NF-177)', function (): void {
    $callers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Services/Integrations'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('/\bHttp::|\bcurl_exec\b|GuzzleHttp\\\\Client\b/', php_strip_whitespace($file->getPathname())) === 1) {
            $callers[] = $file->getBasename();
        }
    }

    expect($callers)->toEqualCanonicalizing(['RemoteFileFetcher.php', 'WebhookSender.php']);
});

it('says on the settings page that there is no address yet (NF-173)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ManageIntegrationSettings::class)->assertSee('Нет ни одного действующего адреса');
    webhookEndpoint();
    Livewire::test(ManageIntegrationSettings::class)->assertDontSee('Нет ни одного действующего адреса');
});

it('writes neither the address nor the secret to the log or the notice (NF-177)', function (): void {
    $log = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($log): void {
        $log[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect to '.WEBHOOK_URL)]);
    $settings = app(NotificationSettings::class);
    $settings->notify_shop_email = true;
    $settings->notify_emails = ['owner@example.com'];
    $settings->save();
    $admin = User::factory()->admin()->create();
    [$endpoint, $secret] = app(WebhookEndpoints::class)->create($admin, ['name' => 'x', 'url' => WEBHOOK_URL, 'events' => ['order.created'], 'request_types' => ['order']]);
    $endpoint->forceFill(['failures_since_success' => WebhookBreaker::FAILURES_TO_DISABLE - 1, 'failing_since' => now()->subDays(3)])->save();

    runDelivery(pendingDelivery($endpoint));

    Queue::assertPushed(SendWebhookAlert::class, function (SendWebhookAlert $job) use ($secret): bool {
        $payload = serialize($job);

        return ! str_contains($payload, 'topsecret') && ! str_contains($payload, $secret);
    });
    expect(implode("\n", $log->getArrayCopy()))->not->toContain('topsecret')->not->toContain($secret);
});

it('counts overdue messages only, not those that wait for a retry (WH-13)', function (): void {
    $endpoint = webhookEndpoint();
    pendingDelivery($endpoint, ['created_at' => now()->subHours(9), 'attempts' => 4, 'next_attempt_at' => now()->addHours(6)]);

    expect(app(WebhookHealth::class)->get()['stale'])->toBe(0);

    pendingDelivery($endpoint, ['next_attempt_at' => now()->subHours(3)]);
    pendingDelivery($endpoint, ['next_attempt_at' => now()->subHour()]);
    pendingDelivery(webhookEndpoint(attributes: ['is_active' => false]), ['next_attempt_at' => now()->subHours(3)]);

    expect(app(WebhookHealth::class)->get()['stale'])->toBe(1);

    webhooksOn(['webhooks_enabled' => false]);
    expect(app(WebhookHealth::class)->get()['stale'])->toBe(0);
});

it('sends no check while webhooks are off (WH-01)', function (): void {
    Http::fake(['*' => Http::response('ok')]);
    $admin = User::factory()->admin()->create();
    $endpoint = webhookEndpoint(attributes: ['disabled_at' => now()]);
    webhooksOn(['webhooks_enabled' => false]);
    $service = app(WebhookEndpoints::class);

    foreach (['test', 'enable'] as $method) {
        expect(fn () => $service->{$method}($admin, $endpoint))->toThrow(ValidationException::class, __('integrations.webhooks.errors.test_off'));
    }

    Http::assertNothingSent();
    expect(WebhookDelivery::query()->count())->toBe(0)
        ->and($endpoint->refresh()->disabled_at)->not->toBeNull();

    $this->actingAs($admin);
    Livewire::test(ListWebhookEndpoints::class)
        ->assertTableActionDisabled('test', $endpoint)
        ->assertTableActionDisabled('enable', $endpoint);

    webhooksOn();
    Livewire::test(ListWebhookEndpoints::class)->assertTableActionEnabled('test', $endpoint);

    expect($service->enable($admin, $endpoint)->successful())->toBeTrue()
        ->and($endpoint->refresh()->disabled_at)->toBeNull();
    Http::assertSentCount(1);
});
