<?php

declare(strict_types=1);

use App\Jobs\SendApiTokenNotice;
use App\Mail\ApiTokenExpiringMail;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Services\System\Cleanup;
use App\Settings\B2bSettings;
use App\Settings\IntegrationSettings;
use App\Settings\NotificationSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo('2027-02-01 10:00:00');
    $notifications = app(NotificationSettings::class);
    $notifications->notify_shop_email = true;
    $notifications->notify_emails = ['owner@example.test'];
    $notifications->save();
});

it('tells the shop once, 14 days before a token expires (API-02, NF-175)', function (): void {
    apiOn();
    Queue::fake();
    [$soon, $plain] = apiToken(null, ['expires_at' => now()->addDays(14)]);
    apiToken(null, ['expires_at' => now()->addDays(15)]);
    apiToken(null, ['expires_at' => now()->subDay()]);
    apiToken(null, ['expires_at' => null]);
    apiToken(null, ['expires_at' => now()->addDays(3), 'revoked_at' => now()]);

    $this->artisan('shop:b2b')->expectsOutput(__('api.command.tokens', ['count' => 1]))->assertSuccessful();
    $this->artisan('shop:b2b')->expectsOutput(__('api.command.tokens', ['count' => 0]))->assertSuccessful();

    Queue::assertPushed(SendApiTokenNotice::class, 1);
    expect($soon->fresh()->expiry_notified_at)->not->toBeNull();

    $job = Queue::pushed(SendApiTokenNotice::class)->first();
    Mail::fake();
    app()->call([$job, 'handle']);
    Mail::assertSent(ApiTokenExpiringMail::class, fn (ApiTokenExpiringMail $mail): bool => $mail->hasTo('owner@example.test')
        && str_contains($mail->body, $soon->token_prefix) && str_contains($mail->body, '15.02.2027') && ! str_contains($mail->body, $plain));
});

it('asks nothing while the API was never on, in the command and in the cleanup (NF-175)', function (): void {
    app(IntegrationSettings::class)->api_seen;
    // NF-173: the step of price lists only reads its settings, warm on a running shop.
    app(B2bSettings::class)->contract_prices_enabled;
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $this->artisan('shop:b2b')->assertSuccessful();
    expect($sql)->toBe([]);

    app(Cleanup::class)->run(microtime(true) + 30);
    expect(implode(' ', $sql))->not->toContain('api_requests')->not->toContain('api_idempotency_keys');
});

it('purges the journal past its term and keys older than a day (API-10, API-12)', function (): void {
    apiOn(['api_journal_days' => 30]);
    [$token] = apiToken();
    ApiRequest::factory()->create(['api_token_id' => $token->id, 'created_at' => now()->subDays(31)]);
    $kept = ApiRequest::factory()->create(['api_token_id' => $token->id, 'created_at' => now()->subDays(29)]);
    ApiIdempotencyKey::factory()->create(['api_token_id' => $token->id, 'created_at' => now()->subHours(25)]);
    $recent = ApiIdempotencyKey::factory()->create(['api_token_id' => $token->id, 'created_at' => now()->subHours(23)]);

    $summary = app(Cleanup::class)->run(microtime(true) + 30);

    expect([$summary['api_requests'], $summary['api_idempotency_keys']])->toBe([1, 1])
        ->and(ApiRequest::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(ApiIdempotencyKey::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(ApiToken::query()->count())->toBe(1);
    $this->artisan('shop:cleanup')->expectsOutput(__('cleanup.api_requests', ['count' => 0]))->assertSuccessful();
});
