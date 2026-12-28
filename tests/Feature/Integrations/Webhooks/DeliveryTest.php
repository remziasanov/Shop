<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use App\Jobs\DeliverWebhook;
use App\Jobs\SendWebhookAlert;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Import\HostResolver;
use App\Services\Integrations\Webhooks\WebhookDeliverer;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Integrations\Webhooks\WebhookSigner;
use App\Settings\NotificationSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeHostResolver;

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    webhooksOn();
});

/** The signature the receiver would compute (WH-05). */
function expectedSignature(string $secret, string $timestamp, string $body): string
{
    return 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
}

it('posts a signed message and marks it sent (WH-05, WH-07)', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    $endpoint = webhookEndpoint(attributes: ['secret' => 'whsec_test']);
    $delivery = runDelivery(pendingDelivery($endpoint, ['payload' => '{"a":1}', 'event' => WebhookEvent::OrderCreated]));

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Sent)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_http_status)->toBe(200)
        ->and($delivery->sent_at)->not->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($endpoint->refresh()->last_success_at)->not->toBeNull();

    Http::assertSent(function (Request $request) use ($delivery): bool {
        $timestamp = $request->header('X-Shop-Timestamp')[0];
        $signature = $request->header('X-Shop-Signature')[0];

        return $request->method() === 'POST'
            && $request->url() === 'https://hooks.example.com/shop'
            && $request->body() === '{"a":1}'
            && $request->header('X-Shop-Event')[0] === 'order.created'
            && $request->header('X-Shop-Delivery')[0] === $delivery->event_uuid
            && $request->header('User-Agent')[0] === 'ShopWebhook/1'
            && $request->header('Content-Type')[0] === 'application/json'
            && $timestamp === (string) now()->getTimestamp()
            && $signature === expectedSignature('whsec_test', $timestamp, '{"a":1}')
            && $signature !== expectedSignature('whsec_test', $timestamp, '{"a":2}')
            && $signature !== expectedSignature('whsec_test', (string) ((int) $timestamp + 1), '{"a":1}');
    });
});

it('signs with both secrets for a day after a rotation (WH-05, D-396)', function (): void {
    Http::fake(['*' => Http::response('', 204)]);
    $endpoint = webhookEndpoint(attributes: ['secret' => 'whsec_old']);
    $new = app(WebhookEndpoints::class)->rotateSecret(User::factory()->admin()->create(), $endpoint);
    expect($new)->toStartWith('whsec_')->toHaveLength(49)->not->toBe('whsec_old');

    $signatures = function () use ($endpoint): array {
        runDelivery(pendingDelivery($endpoint));
        $header = Http::recorded()->last()[0]->header('X-Shop-Signature')[0];

        return explode(',', $header);
    };

    $timestamp = (string) now()->getTimestamp();
    expect($signatures())->toBe([expectedSignature($new, $timestamp, '{}'), expectedSignature('whsec_old', $timestamp, '{}')]);

    $this->travel(25)->hours();
    expect($signatures())->toBe([expectedSignature($new, (string) now()->getTimestamp(), '{}')]);
});

it('recomputes the timestamp and signature on every attempt, the id and body stay (WH-05)', function (): void {
    Http::fakeSequence()->push('', 500)->push('', 200);
    $endpoint = webhookEndpoint(attributes: ['secret' => 'whsec_test']);
    $delivery = runDelivery(pendingDelivery($endpoint, ['payload' => '{"x":1}']));

    $this->travelTo($delivery->next_attempt_at);
    runDelivery($delivery);

    [$first, $second] = Http::recorded()->map(fn (array $pair): Request => $pair[0])->all();
    expect($second->header('X-Shop-Timestamp')[0])->not->toBe($first->header('X-Shop-Timestamp')[0])
        ->and($second->header('X-Shop-Signature')[0])->not->toBe($first->header('X-Shop-Signature')[0])
        ->and($second->header('X-Shop-Delivery'))->toBe($first->header('X-Shop-Delivery'))
        ->and($second->body())->toBe($first->body());
});

it('tries seven times on the schedule of 1, 5, 30 minutes, 2, 6 and 24 hours, then gives up (WH-07)', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);
    $delays = [];

    foreach (range(1, 7) as $attempt) {
        $delivery = runDelivery($delivery);
        expect($delivery->attempts)->toBe($attempt)->and($delivery->last_error)->toBe(WebhookFailure::HttpStatus);

        if ($delivery->status !== WebhookDeliveryStatus::Pending) {
            break;
        }

        $delays[] = (int) round(now()->diffInSeconds($delivery->next_attempt_at, true));
        $this->travelTo($delivery->next_attempt_at);
    }

    expect($delays)->toBe([60, 300, 1800, 7200, 21600, 86400])
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Dead)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($endpoint->refresh()->disabled_at)->toBeNull();
});

it('moves the next attempt to the time of Retry-After up to an hour (WH-07)', function (): void {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '900'])]);
    $delivery = runDelivery(pendingDelivery(webhookEndpoint()));

    expect($delivery->last_error)->toBe(WebhookFailure::RateLimited)
        ->and((int) round(now()->diffInSeconds($delivery->next_attempt_at, true)))->toBe(900);
});

it('records timeouts and connection errors, without the answer body (WH-06, WH-07)', function (): void {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
    expect(runDelivery(pendingDelivery(webhookEndpoint()))->last_error)->toBe(WebhookFailure::Timeout);
});

it('does not follow a redirect (WH-06)', function (): void {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/x'])]);
    $delivery = runDelivery(pendingDelivery(webhookEndpoint()));

    expect($delivery->last_error)->toBe(WebhookFailure::Redirect)->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending);
    Http::assertSentCount(1);
});

it('refuses an address that points inside at save time (WH-06)', function (string $url): void {
    $endpoints = app(WebhookEndpoints::class);
    app()->instance(HostResolver::class, new FakeHostResolver(['inside.example.com' => ['10.0.0.5']]));
    $admin = User::factory()->admin()->create();

    expect(fn () => app(WebhookEndpoints::class)->create($admin, ['name' => 'x', 'url' => $url, 'events' => ['order.created'], 'request_types' => ['order']]))
        ->toThrow(ValidationException::class)
        ->and(WebhookEndpoint::query()->count())->toBe(0);
})->with([
    'http' => 'http://hooks.example.com/x',
    'private name' => 'https://inside.example.com/x',
    'loopback' => 'https://127.0.0.1/x',
    'legacy numeric' => 'https://0x7f000001/x',
    'credentials' => 'https://a:b@hooks.example.com/x',
    'fragment' => 'https://hooks.example.com/x#y',
    'port' => 'https://hooks.example.com:25/x',
    'localhost' => 'https://localhost/x',
]);

it('checks the address again when sending: a name that moved to a private address is not contacted (WH-06)', function (): void {
    Http::fake();
    $resolver = new class implements HostResolver
    {
        public string $ip = '93.184.216.34';

        public function resolve(string $host): array
        {
            return [$this->ip];
        }
    };
    app()->instance(HostResolver::class, $resolver);
    $admin = User::factory()->admin()->create();
    [$endpoint] = app(WebhookEndpoints::class)->create($admin, ['name' => 'x', 'url' => 'https://moving.example.com/x', 'events' => ['order.created'], 'request_types' => ['order']]);

    $resolver->ip = '169.254.169.254';
    $delivery = runDelivery(pendingDelivery($endpoint));

    expect($delivery->last_error)->toBe(WebhookFailure::Address)->and($delivery->attempts)->toBe(1);
    Http::assertNothingSent();
});

it('switches an address off on 410 with one notice and cancels what waits (WH-07, WH-08)', function (): void {
    $settings = app(NotificationSettings::class);
    $settings->notify_shop_email = true;
    $settings->notify_emails = ['owner@example.com'];
    $settings->save();
    Http::fake(['*' => Http::response('', 410)]);
    $endpoint = webhookEndpoint();
    $other = pendingDelivery($endpoint);
    $delivery = runDelivery(pendingDelivery($endpoint));

    expect($endpoint->refresh()->disabled_reason)->toBe(WebhookDisableReason::Gone)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Cancelled)
        ->and($other->refresh()->status)->toBe(WebhookDeliveryStatus::Cancelled);
    Queue::assertPushed(SendWebhookAlert::class, 1);
    Queue::assertPushed(SendWebhookAlert::class, fn (SendWebhookAlert $job): bool => $job->to === 'owner@example.com'
        && $job->params['host'] === 'hooks.example.com' && ! str_contains(implode(' ', $job->params), 'https://'));

    runDelivery(pendingDelivery($endpoint));
    Http::assertSentCount(1);
});

it('never sends a message it cannot sign: an unreadable secret disables the address (WH-05, NF-177)', function (): void {
    Http::fake();
    $endpoint = webhookEndpoint();
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['secret' => 'garbage']);

    runDelivery(pendingDelivery($endpoint));

    expect($endpoint->refresh()->disabled_reason)->toBe(WebhookDisableReason::SecretUnreadable);
    Http::assertNothingSent();
});

it('waits without sending while webhooks are off or the address is inactive (WH-01)', function (): void {
    Http::fake();
    $endpoint = webhookEndpoint();
    $delivery = pendingDelivery($endpoint);
    webhooksOn(['webhooks_enabled' => false]);
    runDelivery($delivery);
    webhooksOn();
    $endpoint->forceFill(['is_active' => false])->save();
    runDelivery($delivery);

    expect($delivery->refresh()->attempts)->toBe(0)->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending);
    Http::assertNothingSent();
});

it('erases a body with contacts after delivery and keeps one without (WH-12)', function (): void {
    webhooksOn(['integrations_policy_ack' => true]);
    Http::fake(['*' => Http::response('', 200)]);
    $endpoint = webhookEndpoint(attributes: ['with_contacts' => true]);
    $contacts = runDelivery(pendingDelivery($endpoint, ['payload' => '{"data":{"customer":{"name":"A"}}}']));
    $plain = runDelivery(pendingDelivery($endpoint, ['payload' => '{"data":{}}']));

    expect($contacts->payload)->toBeNull()->and($contacts->payload_sha256)->not->toBe('')
        ->and($plain->payload)->toBe('{"data":{}}');
});

it('removes the customer block once contacts may no longer leave (NF-178)', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $endpoint = webhookEndpoint(attributes: ['with_contacts' => true]);
    $delivery = runDelivery(pendingDelivery($endpoint, ['payload' => '{"data":{"customer":{"name":"Секрет"}}}']));

    expect((string) $delivery->payload)->not->toContain('Секрет');
    Http::assertSent(fn (Request $request): bool => ! str_contains($request->body(), 'customer'));
});

it('signs with the documented algorithm (WH-05)', function (): void {
    expect(WebhookSigner::header(['s'], 100, 'b'))->toBe('v1='.hash_hmac('sha256', '100.b', 's'))
        ->and(WebhookDeliverer::LADDER)->toHaveCount(6)
        ->and(app(DeliverWebhook::class, ['deliveryId' => 1])->tries)->toBe(1)
        ->and(app(DeliverWebhook::class, ['deliveryId' => 1])->timeout)->toBeLessThanOrEqual(40);
});
