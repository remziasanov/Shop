<?php

declare(strict_types=1);

use App\Enums\CheckStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Jobs\CollectStockWebhooks;
use App\Jobs\DeliverWebhook;
use App\Models\Customer;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookStockMark;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Integrations\Webhooks\WebhookHealth;
use App\Services\Integrations\Webhooks\WebhookMaintenance;
use App\Services\System\Cleanup;
use App\Services\System\EnvironmentChecker;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** @return list<string> the queries that touch the webhook tables */
function webhookQueries(Closure $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return array_values(array_filter($queries, fn (string $query): bool => str_contains($query, 'webhook')));
}

it('asks nothing while no integration was ever switched on (NF-175)', function (): void {
    webhooksOn(['webhooks_enabled' => false, 'webhooks_seen' => false]);
    webhookEndpoint();
    app(IntegrationSettings::class)->toArray();

    DB::enableQueryLog();
    Artisan::call('shop:integrations');
    expect(DB::getQueryLog())->toBe([])
        ->and(webhookQueries(fn () => app(Cleanup::class)->run(microtime(true) + 45)))->toBe([])
        ->and(webhookQueries(fn () => app(CustomerAnonymizer::class)->anonymize(Customer::factory()->create())))->toBe([]);
    Queue::assertNothingPushed();
});

it('queues again the messages that lost their job, once per sweep (WH-07, NF-175)', function (): void {
    $this->travelTo('2027-03-01 12:00:00');
    webhooksOn();
    $endpoint = webhookEndpoint();
    $lost = pendingDelivery($endpoint, ['next_attempt_at' => now()->subMinutes(5)]);
    $due = pendingDelivery($endpoint, ['next_attempt_at' => now()]);
    $later = pendingDelivery($endpoint, ['next_attempt_at' => now()->addHour()]);
    WebhookStockMark::factory()->create();

    Artisan::call('shop:integrations');

    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(fn (DeliverWebhook $job): bool => $job->deliveryId === $lost->id);
    Queue::assertPushed(CollectStockWebhooks::class, 1);
    // The job is delayed to the moment the message becomes due again.
    Queue::assertPushed(fn (DeliverWebhook $job): bool => $job->delay->getTimestamp() === now()->addSeconds(120)->getTimestamp());
    expect($lost->refresh()->next_attempt_at->getTimestamp())->toBe(now()->addSeconds(120)->getTimestamp())
        ->and($due->refresh()->attempts)->toBe(0)->and($later->refresh()->attempts)->toBe(0);

    // Another sweep while that job still waits: nothing more (the message that was due now is not late yet either).
    $due->delete();
    $this->travel(3)->minutes();
    Artisan::call('shop:integrations');
    Queue::assertPushed(DeliverWebhook::class, 1);
});

it('drops an expired previous secret and runs nothing while off (WH-05, WH-01)', function (): void {
    webhooksOn();
    $endpoint = webhookEndpoint(attributes: ['previous_secret' => 'whsec_old', 'previous_secret_until' => now()->subMinute()]);
    app(WebhookMaintenance::class)->sweep(microtime(true) + 20);

    expect($endpoint->refresh()->getRawOriginal('previous_secret'))->toBeNull();

    webhooksOn(['webhooks_enabled' => false]);
    pendingDelivery($endpoint, ['next_attempt_at' => now()->subHour()]);
    app(WebhookMaintenance::class)->sweep(microtime(true) + 20);
    Queue::assertNothingPushed();
});

it('deletes journal rows past the term in chunks (WH-12, NF-175)', function (): void {
    webhooksOn(['webhook_journal_days' => 30]);
    $endpoint = webhookEndpoint();
    $old = now()->subDays(31);
    $rows = array_map(fn (int $i): array => [
        'webhook_endpoint_id' => $endpoint->id, 'event' => 'ping', 'event_uuid' => sprintf('%036d', $i), 'payload_sha256' => 'x', 'payload_bytes' => 1,
        'status' => 'sent', 'attempts' => 1, 'created_at' => $old, 'updated_at' => $old,
    ], range(1, 1500));

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('webhook_deliveries')->insert($chunk);
    }

    $fresh = pendingDelivery($endpoint);

    Artisan::call('shop:cleanup');

    expect(WebhookDelivery::query()->pluck('id')->all())->toBe([$fresh->id])
        ->and(Artisan::output())->toContain('журнала вебхуков: 1500');
});

it('cancels and erases the unsent messages of an anonymized customer (WH-12, CA-17)', function (): void {
    webhooksOn();
    $endpoint = webhookEndpoint();
    $customer = Customer::factory()->create();
    $order = newOrder();
    $order->forceFill(['customer_id' => $customer->id])->save();
    $mine = pendingDelivery($endpoint, ['subject_type' => 'order', 'subject_id' => $order->id, 'payload' => '{"data":{"customer":{}}}']);
    $other = pendingDelivery($endpoint, ['subject_type' => 'order', 'subject_id' => newOrder()->id]);

    app(CustomerAnonymizer::class)->anonymize($customer, User::factory()->admin()->create());

    expect($mine->refresh()->status)->toBe(WebhookDeliveryStatus::Cancelled)->and($mine->payload)->toBeNull()
        ->and($other->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

it('reports the state in shop:doctor once webhooks were switched on (WH-13)', function (): void {
    webhooksOn(['webhooks_enabled' => false, 'webhooks_seen' => false]);
    $keys = fn (): array => collect(app(EnvironmentChecker::class)->run())->keyBy->key->all();
    expect($keys())->not->toHaveKey('webhooks')->toHaveKeys(['ext_xmlreader', 'ext_xmlwriter', 'ext_zip', 'exchange_in_dir', 'exchange_out_dir']);

    webhooksOn(['integrations_policy_ack' => false]);
    $endpoint = webhookEndpoint(attributes: ['with_contacts' => true, 'paused_until' => now()->addHour(), 'pause_step' => 1]);
    webhookEndpoint(attributes: ['disabled_at' => now()]);
    pendingDelivery($endpoint, ['next_attempt_at' => now()->subHours(3)]);
    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['secret' => 'garbage']);

    $row = $keys()['webhooks'];

    expect($row->status)->toBe(CheckStatus::Warning)
        ->and($row->value)->toContain('приостановлено адресов: 1')->toContain('отключено адресов: 1')
        ->toContain('больше чем на 2 часа: 1')->toContain('нечитаемых секретов: 1')->toContain('без отметки о политике: 1');
});

it('tells a stopped queue from messages waiting for a retry or a pause in shop:doctor (WH-13)', function (): void {
    webhooksOn();
    $stale = fn (): int => app(WebhookHealth::class)->get()['stale'];
    $working = webhookEndpoint();
    $paused = webhookEndpoint(attributes: ['paused_until' => now()->addMinutes(30), 'pause_step' => 2]);

    // A receiver down for hours: its messages wait for the next step of the retry ladder or for the end of the pause.
    pendingDelivery($working, ['attempts' => 3, 'created_at' => now()->subHours(5), 'next_attempt_at' => now()->addHours(4)]);
    pendingDelivery($paused, ['attempts' => 0, 'created_at' => now()->subHours(5), 'next_attempt_at' => now()->addMinutes(30)]);
    expect($stale())->toBe(0);

    // The scheduler runs and the queue does not: the sweep keeps moving the due time, the message is never tried.
    pendingDelivery($working, ['attempts' => 0, 'created_at' => now()->subHours(3), 'next_attempt_at' => now()->addMinutes(2)]);
    expect($stale())->toBe(1);

    // The cron is stopped too: the due time stays in the past.
    pendingDelivery($working, ['attempts' => 1, 'created_at' => now()->subHours(4), 'next_attempt_at' => now()->subHours(3)]);
    expect($stale())->toBe(2);
});

it('enqueues one job per message however long the queue stands still (WH-07, NF-175)', function (): void {
    $real = app('queue');
    config(['queue.default' => 'database']);
    $this->travelTo('2027-03-01 12:00:00');
    webhooksOn();
    // A real database queue with nobody working it.
    Queue::swap($real);
    $endpoint = webhookEndpoint();
    pendingDelivery($endpoint, ['next_attempt_at' => now()->subMinutes(5)]);
    pendingDelivery($endpoint, ['next_attempt_at' => now()->subMinutes(5)]);
    $jobs = fn (): int => DB::table('jobs')->where('payload', 'like', '%DeliverWebhook%')->count();

    Artisan::call('shop:integrations');
    expect($jobs())->toBe(2);

    foreach ([10, 10] as $minutes) {
        $this->travel($minutes)->minutes();
        Artisan::call('shop:integrations');
    }

    expect($jobs())->toBe(2);

    // The worker took them and they were lost: the next pass queues them again.
    DB::table('jobs')->delete();
    Artisan::call('shop:integrations');
    expect($jobs())->toBe(2);
});
