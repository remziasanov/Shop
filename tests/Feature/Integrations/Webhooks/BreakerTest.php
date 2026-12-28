<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisableReason;
use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Integrations\Webhooks\WebhookMaintenance;
use App\Services\Integrations\Webhooks\WebhookThrottle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    webhooksOn();
});

it('pauses an address after three failures in a row; the rest wait and spend no attempt (WH-08)', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $endpoint = webhookEndpoint();
    $deliveries = collect(range(1, 5))->map(fn () => pendingDelivery($endpoint));

    $deliveries->take(3)->each(fn (WebhookDelivery $d) => runDelivery($d));

    expect($endpoint->refresh()->pause_step)->toBe(1)
        ->and((int) round(now()->diffInSeconds($endpoint->paused_until, true)))->toBe(60);

    $waiting = runDelivery($deliveries[3]);
    expect($waiting->attempts)->toBe(0)
        ->and($waiting->next_attempt_at->getTimestamp())->toBe($endpoint->paused_until->getTimestamp())
        ->and($deliveries[4]->refresh()->next_attempt_at->getTimestamp())->toBe($endpoint->paused_until->getTimestamp());
    Http::assertSentCount(3);
});

it('sends one probe after a pause; a success resumes the waiting messages, a failure takes the next step (WH-08)', function (): void {
    $status = 500;
    Http::fake(['*' => function () use (&$status) {
        return Http::response('', $status);
    }]);
    $endpoint = webhookEndpoint();
    $deliveries = collect(range(1, 5))->map(fn () => pendingDelivery($endpoint));
    $deliveries->take(3)->each(fn (WebhookDelivery $d) => runDelivery($d));

    $this->travel(61)->seconds();
    runDelivery($deliveries[3]);
    // The other ones keep waiting while the probe is out.
    expect($endpoint->refresh()->pause_step)->toBe(2)
        ->and((int) round(now()->diffInSeconds($endpoint->paused_until, true)))->toBe(300);

    $status = 200;
    $this->travel(301)->seconds();
    Queue::fake();
    $probe = runDelivery($deliveries[4]);

    expect($probe->status)->toBe(WebhookDeliveryStatus::Sent)
        ->and($endpoint->refresh()->pause_step)->toBe(0)
        ->and($endpoint->paused_until)->toBeNull()
        ->and($endpoint->failures_in_row)->toBe(0)
        ->and($endpoint->failures_since_success)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull();
    Queue::assertPushed(DeliverWebhook::class);

    foreach ($deliveries->take(4) as $delivery) {
        expect(runDelivery($delivery)->status)->toBe(WebhookDeliveryStatus::Sent);
    }
});

it('switches off only after 36 hours without success and at least 20 failures (WH-08)', function (int $hours, int $failures, bool $disabled): void {
    Http::fake(['*' => Http::response('', 500)]);
    $endpoint = webhookEndpoint(attributes: ['failures_since_success' => $failures - 1, 'failing_since' => now()->subHours($hours)]);
    $other = pendingDelivery($endpoint, ['next_attempt_at' => now()->addDay()]);
    runDelivery(pendingDelivery($endpoint));

    expect($endpoint->refresh()->disabled_at !== null)->toBe($disabled)
        ->and($other->refresh()->status)->toBe($disabled ? WebhookDeliveryStatus::Cancelled : WebhookDeliveryStatus::Pending);
})->with([
    'both' => [37, 20, true],
    'too early' => [35, 40, false],
    'too few' => [100, 19, false],
]);

it('switches off by time in the sweep, with no attempt at all (WH-08, NF-175)', function (): void {
    $endpoint = webhookEndpoint(attributes: ['failures_since_success' => 25, 'failing_since' => now()->subHours(40), 'paused_until' => now()->addHours(5), 'pause_step' => 5]);

    $result = app(WebhookMaintenance::class)->sweep(microtime(true) + 20);

    expect($result['disabled'])->toBe(1)->and($endpoint->refresh()->disabled_reason)->toBe(WebhookDisableReason::Failures);
});

it('comes back only after a successful check (WH-08, WH-11)', function (): void {
    $status = 500;
    Http::fake(['*' => function () use (&$status) {
        return Http::response('', $status);
    }]);
    $endpoint = webhookEndpoint(attributes: ['disabled_at' => now(), 'disabled_reason' => WebhookDisableReason::Failures]);
    $admin = User::factory()->admin()->create();

    expect(app(WebhookEndpoints::class)->enable($admin, $endpoint)->successful())->toBeFalse()
        ->and($endpoint->refresh()->disabled_at)->not->toBeNull();

    $status = 200;
    expect(app(WebhookEndpoints::class)->enable($admin, $endpoint)->successful())->toBeTrue()
        ->and($endpoint->refresh()->disabled_at)->toBeNull();
});

it('spends at most 20 seconds of queue time a minute on a slow receiver (WH-09, NF-176)', function (): void {
    Http::fake(['*' => function () {
        $this->travel(8)->seconds();

        return Http::response('', 200);
    }]);
    $endpoint = webhookEndpoint();
    $deliveries = collect(range(1, 6))->map(fn () => pendingDelivery($endpoint));
    $minute = now()->format('YmdHi');

    $deliveries->each(fn (WebhookDelivery $d) => runDelivery($d));

    Http::assertSentCount(2);
    expect((int) Cache::get('webhooks:budget:'.$minute))->toBe(16000)->toBeLessThanOrEqual(WebhookThrottle::BUDGET_MS);

    foreach ($deliveries->slice(2) as $delivery) {
        expect($delivery->refresh()->attempts)->toBe(0)
            ->and($delivery->next_attempt_at->format('YmdHi'))->not->toBe($minute)
            ->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending);
    }
});

it('pauses an address after ten slow answers in a row (WH-09)', function (): void {
    Http::fake(['*' => function () {
        $this->travel(6)->seconds();

        return Http::response('', 200);
    }]);
    $endpoint = webhookEndpoint(attributes: ['slow_in_row' => 9]);

    runDelivery(pendingDelivery($endpoint));

    expect($endpoint->refresh()->pause_step)->toBe(1)
        ->and($endpoint->paused_until->isFuture())->toBeTrue()
        ->and($endpoint->slow_in_row)->toBe(0);
});

it('sends at most 60 messages a minute to one address, the rest wait without an attempt (WH-09)', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    $endpoint = webhookEndpoint();

    foreach (range(1, WebhookThrottle::PER_MINUTE) as $i) {
        app(WebhookThrottle::class)->hit($endpoint->id);
    }

    $delivery = runDelivery(pendingDelivery($endpoint));

    expect($delivery->attempts)->toBe(0)->and($delivery->next_attempt_at->isFuture())->toBeTrue();
    Http::assertNothingSent();
});
