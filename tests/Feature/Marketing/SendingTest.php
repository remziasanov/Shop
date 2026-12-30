<?php

declare(strict_types=1);

use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Enums\MarketingMessageKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingPauseReason;
use App\Enums\MarketingSkipReason;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Resources\MarketingMessages\MarketingMessageResource;
use App\Filament\Resources\MarketingMessages\Pages\ListMarketingMessages;
use App\Filament\Widgets\MarketingPauseWidget;
use App\Jobs\SendMailNotification;
use App\Jobs\SendMarketingMessage;
use App\Mail\MarketingMail;
use App\Mail\MarketingTestMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Models\Customer;
use App\Models\MarketingConsent;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\PromoLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Home\HomePageRenderer;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\FrequencyCap;
use App\Services\Marketing\MailFailure;
use App\Services\Marketing\MailFailureClassifier;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingDeferred;
use App\Services\Marketing\MarketingDispatcher;
use App\Services\Marketing\MarketingOutbox;
use App\Services\Marketing\MarketingPause;
use App\Services\Marketing\MarketingRetention;
use App\Services\Marketing\MessageAttribution;
use App\Services\Marketing\ReengagementState;
use App\Services\Marketing\RefusalMemory;
use App\Services\Marketing\SystemLinks;
use App\Services\Marketing\TelegramMarketingMessage;
use App\Services\Promo\PromoLinkSaver;
use App\Settings\LegalSettings;
use App\Settings\ReengagementSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Support/telegram_staff.php';

/*
 * ML-01…ML-12: the queue of advertising messages, the limits and the sending job.
 */

beforeEach(function (): void {
    // A weekday at noon, inside the default window.
    $this->travelTo('2026-12-23 12:00:00');
    $this->committedFixtures = false;
    Mail::fake();
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql' && ($this->committedFixtures ?? false)) {
        Artisan::call('migrate:fresh');
    }
});

/** Claims one row and runs its job. */
function sendOne(MarketingMessage $message): MarketingMessage
{
    DB::table('marketing_messages')->where('id', $message->id)->update(['status' => 'sending', 'claimed_at' => now()]);
    app()->call([new SendMarketingMessage($message->id), 'handle']);

    return $message->fresh();
}

/** Makes the mailer fail like a server reply; call again to change the reply. */
function failMail(Throwable $error): void
{
    static $reply = null;
    $reply = $error;

    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnSelf();
    Mail::shouldReceive('send')->andReturnUsing(function () use (&$reply): void {
        throw $reply;
    });
}

function smtpError(int $code, string $text, string $expected = '"250"'): UnexpectedResponseException
{
    return new UnexpectedResponseException('Expected response code '.$expected.' but got code "'.$code.'", with message "'.$code.' '.$text.'".', $code);
}

it('stores one row per customer and channel without address or text (ML-01)', function (): void {
    marketingSettings();
    $customer = consenting();
    $outbox = app(MarketingOutbox::class);

    $first = $outbox->enqueue(MarketingMessageKind::Mailing, MarketingChannel::Email, $customer, 'mailing:1:'.$customer->id.':email');
    $second = $outbox->enqueue(MarketingMessageKind::Mailing, MarketingChannel::Email, $customer, 'mailing:1:'.$customer->id.':email');

    expect($first)->not->toBeNull()->and($second)->toBeNull()->and(MarketingMessage::query()->count())->toBe(1)
        ->and($first->priority)->toBe(5)
        ->and(array_keys($first->fresh()->getAttributes()))->not->toContain('email', 'name', 'body');

    // No consent on the channel, or a switched-off feature: nothing is written.
    expect($outbox->enqueue(MarketingMessageKind::Mailing, MarketingChannel::Telegram, $customer, 'x'))->toBeNull()
        ->and($outbox->enqueue(MarketingMessageKind::AbandonedCart, MarketingChannel::Email, $customer, 'y'))->toBeNull();
});

it('does not touch the journal while every feature is off or outside the hours (ML-02, ML-04)', function (): void {
    $customer = consenting();
    queuedMessage($customer);
    Queue::fake();
    DB::enableQueryLog();
    Artisan::call('shop:mailings');
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect(implode(' ', $queries))->not->toContain('marketing_messages');
    Queue::assertNothingPushed();

    marketingSettings();
    $this->travelTo('2026-12-23 20:00:00');
    expect(app(MarketingDispatcher::class)->run())->toBe(0);
    $this->travelTo('2026-12-23 09:59:00');
    expect(app(MarketingDispatcher::class)->run())->toBe(0);

    $this->travelTo('2026-12-23 12:00:00');
    marketingSettings(['send_weekdays' => [6, 7]]);
    expect(app(MarketingDispatcher::class)->run())->toBe(0);

    marketingSettings(['send_weekdays' => [1, 2, 3, 4, 5, 6, 7]]);
    expect(app(MarketingDispatcher::class)->run())->toBe(1);
    Queue::assertPushed(SendMarketingMessage::class, 1);
});

it('takes no more than the hourly and daily limits allow, by priority (ML-02, ML-03)', function (): void {
    marketingSettings(['email_per_hour' => 24, 'email_per_day' => 5, 'abandoned_cart_enabled' => true]);
    Queue::fake();

    foreach (range(1, 10) as $i) {
        queuedMessage(consenting());
    }
    $urgent = queuedMessage(consenting(), extra: ['kind' => MarketingMessageKind::AbandonedCart, 'priority' => 1]);

    // At most ceil(24 / 12) a run.
    expect(app(MarketingDispatcher::class)->run())->toBe(2)
        ->and($urgent->fresh()->status)->toBe(MarketingMessageStatus::Sending);

    expect(app(MarketingDispatcher::class)->run())->toBe(2)
        ->and(app(MarketingDispatcher::class)->run())->toBe(1)
        ->and(app(MarketingDispatcher::class)->run())->toBe(0);

    // Sent rows of the last day count, older ones do not.
    MarketingMessage::query()->where('status', 'sending')->update(['status' => 'sent', 'send_started_at' => now(), 'sent_at' => now()]);
    expect(app(MarketingDispatcher::class)->run())->toBe(0);
    $this->travelTo('2026-12-24 12:01:00');
    expect(app(MarketingDispatcher::class)->run())->toBe(2);
});

it('queues one job for a row and never more than 42 in a run (ML-02, NF-117)', function (): void {
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 5000]);
    Queue::fake();

    foreach (range(1, 60) as $i) {
        queuedMessage(consenting());
    }

    expect(app(MarketingDispatcher::class)->run())->toBe(42);
    Queue::assertPushed(SendMarketingMessage::class, 42);
    expect(app(MarketingDispatcher::class)->run())->toBe(18);
});

it('returns a stuck row to the queue and fails it the third time (ML-02)', function (): void {
    marketingSettings();
    Queue::fake();
    $message = queuedMessage(consenting());
    app(MarketingDispatcher::class)->run();

    foreach ([1, 2] as $attempt) {
        $this->travel(16)->minutes();
        app(MarketingDispatcher::class)->run();
        expect($message->fresh()->attempts)->toBe($attempt)->and($message->fresh()->status)->toBe(MarketingMessageStatus::Sending);
    }

    $this->travel(16)->minutes();
    app(MarketingDispatcher::class)->run();

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Failed);
});

it('never exceeds the limit with two runs at once (ML-03, ML-12)', function (): void {
    $this->travelBack();
    $real = now();
    // This process runs two days behind; the child works on the real clock.
    $this->travelTo($real->copy()->subDays(2)->setTime(12, 0));
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 5, 'send_from' => '00:00', 'send_to' => '23:59']);
    Queue::fake();

    foreach (range(1, 5) as $i) {
        queuedMessage(consenting());
    }

    // Due only for the child, and ahead of the others: without the mutex it takes these five on top of ours.
    foreach (range(1, 5) as $i) {
        queuedMessage(consenting(), extra: ['priority' => 1, 'not_before' => $real->copy()->subDay()]);
    }

    DB::commit();
    $this->committedFixtures = true;
    DB::beginTransaction();

    $child = new Process([PHP_BINARY, base_path('tests/Support/parallel_worker.php'), 'mailings', '0'], base_path(), ['QUEUE_CONNECTION' => 'database']);
    $child->setTimeout(60);

    // The child starts after this run has counted what is left and before it has claimed anything.
    DB::listen(function ($query) use ($child): void {
        if (! $child->isStarted() && str_contains($query->sql, 'count(*)') && str_contains($query->sql, 'marketing_messages')) {
            $child->start();

            for ($i = 0; $i < 60 && $child->isRunning(); $i++) {
                usleep(100_000);
            }
        }
    });

    expect(app(MarketingDispatcher::class)->run())->toBe(5);
    DB::commit();
    $child->wait();

    expect($child->getOutput())->toBe('OK')->and(MarketingMessage::query()->where('status', 'sending')->count())->toBe(5);
})->skip(fn () => DB::getDriverName() !== 'mysql', 'FOR UPDATE needs MySQL');

it('lets the healthy rows pass a recipient that keeps answering «too many» (ML-07, R1)', function (): void {
    marketingSettings(['email_per_hour' => 500]);
    fakeComposer();
    $poisoned = consenting();
    $poison = queuedMessage($poisoned);
    $healthy = queuedMessage(consenting());
    $to = null;
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnUsing(function (string $address) use (&$to) {
        $to = $address;

        return Mail::getFacadeRoot();
    });
    Mail::shouldReceive('send')->andReturnUsing(function () use (&$to, $poisoned): void {
        if ($to === $poisoned->email) {
            throw smtpError(451, '4.7.1 Rate limit exceeded', '"250/251/252"');
        }
    });
    Queue::fake();
    $history = [];

    foreach (range(1, 6) as $cycle) {
        app(MarketingDispatcher::class)->run();

        foreach (MarketingMessage::query()->where('status', 'sending')->orderBy('id')->pluck('id') as $id) {
            app()->call([new SendMarketingMessage((int) $id), 'handle']);
        }

        $history[] = $healthy->fresh()->status->value;
        // Nobody presses anything: the next run comes soon after the pause, the later ones days apart.
        $this->travelTo($cycle === 1 ? now()->addMinutes(65) : now()->addDays(2)->setTime(12, 0));
    }

    expect($history[1])->toBe('sent')
        ->and($poison->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and($poison->fresh()->attempts)->toBe(MarketingDispatcher::MAX_ATTEMPTS);
});

it('counts every started message against the limits, unknown ones too (ML-03, R8)', function (): void {
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 3]);
    Queue::fake();
    queuedMessage(consenting())->forceFill(['status' => 'unknown', 'send_started_at' => now()->subMinutes(5)])->save();
    queuedMessage(consenting())->forceFill(['status' => 'sent', 'send_started_at' => now()->subHours(2), 'sent_at' => now()->subHours(2)])->save();

    foreach (range(1, 4) as $i) {
        queuedMessage(consenting());
    }

    expect(app(MarketingDispatcher::class)->run())->toBe(1);
});

it('writes its own state without dropping the storefront caches or the settings of an admin (R2)', function (): void {
    marketingSettings();
    $this->withoutVite();
    $this->get('/')->assertOk();
    $key = HomePageRenderer::cacheKey();
    $version = CatalogVersion::current();
    expect(Cache::has($key))->toBeTrue();
    Queue::fake();
    queuedMessage(consenting());
    // Saved by an admin after this process read its copy of the settings.
    app(ReengagementSettings::class)->refresh();
    DB::table('settings')->where('group', 'reengagement')->where('name', 'email_per_day')->update(['payload' => '77']);

    Artisan::call('shop:mailings');

    expect(CatalogVersion::current())->toBe($version)->and(Cache::has($key))->toBeTrue()
        ->and(app(ReengagementSettings::class)->refresh()->email_per_day)->toBe(77)
        ->and(app(ReengagementSettings::class)->mailings_last_run_at)->not->toBeNull();
});

it('calls a Telegram account blocked only for a real block (ML-06, R9)', function (int $status, string $description, MarketingMessageStatus $expected, ?MarketingSkipReason $reason): void {
    marketingSettings();
    connectTelegramBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => $status, 'description' => $description], $status)]);
    fakeComposer();

    $message = sendOne(queuedMessage(consenting(email: false, telegram: true), MarketingChannel::Telegram));

    expect($message->status)->toBe($expected)->and($message->skip_reason)->toBe($reason);
})->with([
    'blocked' => [403, 'Forbidden: bot was blocked by the user', MarketingMessageStatus::Skipped, MarketingSkipReason::BotBlocked],
    'no chat' => [400, 'Bad Request: chat not found', MarketingMessageStatus::Failed, null],
    'bad request' => [400, 'Bad Request: message is too long', MarketingMessageStatus::Failed, null],
]);

it('sends the mail with the refusal headers, the footer and the mark, never any raw HTML (ML-09, SB-07)', function (): void {
    marketingSettings(['ad_label' => 'Реклама. ООО «Ромашка»', 'reply_to' => 'reply@example.test']);
    $legal = app(LegalSettings::class);
    $legal->seller_details = 'ИП Примеров';
    $legal->save();
    fakeComposer();
    $customer = consenting();

    $message = sendOne(queuedMessage($customer));

    expect($message->status)->toBe(MarketingMessageStatus::Sent)->and($message->sent_at)->not->toBeNull();
    Mail::assertSent(MarketingMail::class, function (MarketingMail $mail) use ($customer, $message): bool {
        $headers = $mail->headers()->text;
        $html = $mail->render();

        expect($headers['List-Unsubscribe'])->toContain('/unsubscribe/'.$customer->uuid.'/email')->toContain('m='.$message->id)
            ->and($headers['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
            ->and($headers['Precedence'])->toBe('bulk')
            ->and($mail->envelope()->subject)->not->toContain("\n")
            ->and($html)->toContain('Реклама', 'ИП Примеров', __('marketing_mail.unsubscribe'))
            ->and($html)->not->toContain('<script>');

        return $mail->hasTo($customer->email) && $mail->mailer === config('mail.default');
    });
});

it('uses the separate mail box when its variables are set (ML-08)', function (): void {
    marketingSettings();
    config(['mail.mailers.marketing.host' => 'smtp.example.test', 'mail.mailers.marketing.from.address' => 'news@example.test', 'mail.mailers.marketing.from.name' => 'Новости']);
    fakeComposer();

    sendOne(queuedMessage(consenting()));

    Mail::assertSent(MarketingMail::class, fn (MarketingMail $mail): bool => $mail->mailer === 'marketing' && $mail->envelope()->from->address === 'news@example.test');
});

it('lets a staff member send five tests an hour to his own address (ML-08)', function (): void {
    marketingSettings();
    $actor = User::factory()->admin()->create();
    $this->actingAs($actor);
    $page = Livewire::test(ManageReengagementSettings::class);

    foreach (range(1, 6) as $i) {
        $page->callAction('testMailbox');
    }

    Mail::assertSent(MarketingTestMail::class, 5);
});

it('checks consent again at send time (ML-06, SB-11)', function (string $change, MarketingSkipReason $reason): void {
    marketingSettings();
    $composer = fakeComposer();
    $customer = consenting();
    $message = queuedMessage($customer);

    match ($change) {
        'revoke' => app(ConsentService::class)->revoke($customer, MarketingChannel::Email, MarketingConsentSource::Account),
        'block' => $customer->forceFill(['is_blocked' => true])->save(),
        'switch' => marketingSettings(['consent_enabled' => false]),
    };

    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Skipped)
        ->and($message->fresh()->skip_reason)->toBe($reason)
        ->and($composer->abandoned)->toBe([$message->id]);
    Mail::assertNothingSent();
})->with([
    ['revoke', MarketingSkipReason::NoConsent],
    ['block', MarketingSkipReason::Blocked],
    ['switch', MarketingSkipReason::ConsentDisabled],
]);

it('cancels the queue of an anonymized customer and never sends to him (ML-06, NF-122)', function (): void {
    marketingSettings();
    fakeComposer();
    $customer = consenting();
    $message = queuedMessage($customer);
    app(CustomerAnonymizer::class)->anonymize($customer);

    app()->call([new SendMarketingMessage($message->id), 'handle']);

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Cancelled);
    Mail::assertNothingSent();
});

it('never repeats a message that was cut off while sending (ML-06)', function (): void {
    marketingSettings();
    fakeComposer();
    $message = queuedMessage(consenting());
    DB::table('marketing_messages')->where('id', $message->id)->update(['status' => 'sending', 'send_started_at' => now()]);

    app()->call([new SendMarketingMessage($message->id), 'handle']);

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Unknown);
    Mail::assertNothingSent();
});

it('waits outside the hours, while paused and while mailings are off, and expires (ML-04, ML-06)', function (): void {
    marketingSettings();
    fakeComposer();
    $message = queuedMessage(consenting());

    marketingSettings(['mailings_enabled' => false]);
    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Queued);

    marketingSettings(['mailings_enabled' => true]);
    app(MarketingPause::class)->pauseEmail(MarketingPauseReason::Errors);
    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Queued);

    app(MarketingPause::class)->resume(User::factory()->admin()->create());
    $this->travelTo('2026-12-23 22:00:00');
    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Queued);

    $composer = fakeComposer();
    $composer->result = new MarketingDeferred;
    $this->travelTo('2026-12-23 12:00:00');
    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Queued)->and($message->fresh()->attempts)->toBe(0);

    // A cart reminder older than 48 hours.
    marketingSettings(['abandoned_cart_enabled' => true]);
    $old = queuedMessage(consenting(), extra: ['kind' => MarketingMessageKind::AbandonedCart, 'priority' => 1]);
    $this->travel(49)->hours();
    Queue::fake();
    app(MarketingDispatcher::class)->run();
    expect($old->fresh()->skip_reason)->toBe(MarketingSkipReason::Expired);
});

it('retries a temporary failure at most three times (ML-06)', function (): void {
    marketingSettings();
    fakeComposer();
    $message = queuedMessage(consenting());
    failMail(new TransportException('Connection could not be established with host "smtp.example.test".'));

    foreach ([1, 2] as $attempt) {
        expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Queued)->and($message->fresh()->attempts)->toBe($attempt)
            ->and($message->fresh()->not_before->diffInMinutes(now(), true))->toBeGreaterThan(14);
    }

    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Failed);
});

it('holds a refusal against the address once a delivery confirms it (ML-07, SB-12)', function (): void {
    marketingSettings();
    fakeComposer();
    $customer = consenting();
    $refused = false;
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnUsing(function (string $address) use (&$refused, $customer) {
        $refused = $address === $customer->email;

        return Mail::getFacadeRoot();
    });
    Mail::shouldReceive('send')->andReturnUsing(function () use (&$refused, $customer): void {
        if ($refused) {
            throw smtpError(550, 'User '.$customer->email.' unknown', '"250/251/252"');
        }
    });

    $first = sendOne(queuedMessage($customer));

    expect($first->status)->toBe(MarketingMessageStatus::Queued)
        ->and($first->skip_reason)->toBe(MarketingSkipReason::RecipientRejected)
        ->and($first->attempts)->toBe(1)
        ->and($first->error)->not->toContain($customer->email)
        ->and($customer->fresh()->marketing_email_failures)->toBe(0);

    sendOne(queuedMessage(consenting()));

    expect($first->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and($customer->fresh()->marketing_email_failures)->toBe(1)
        ->and($customer->fresh()->marketing_email_failed_at)->toBeNull();

    $second = queuedMessage($customer);
    sendOne($second);
    sendOne(queuedMessage(consenting()));

    expect($second->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and($customer->fresh()->marketing_email_failed_at)->not->toBeNull();
});

it('fails a lone refused row after its attempts without marking the customer (ML-07)', function (): void {
    marketingSettings();
    fakeComposer();
    $customer = consenting();
    failMail(smtpError(550, 'User unknown', '"250/251/252"'));
    $message = queuedMessage($customer);

    foreach (range(1, MarketingDispatcher::MAX_ATTEMPTS) as $attempt) {
        sendOne($message);
    }

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and($message->fresh()->skip_reason)->toBe(MarketingSkipReason::RecipientRejected)
        ->and($customer->fresh()->marketing_email_failures)->toBe(0);
});

it('pauses and suspends nobody when the provider refuses every recipient (ML-07)', function (string $reply): void {
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 5000, 'send_from' => '00:00', 'send_to' => '23:59', 'send_weekdays' => [1, 2, 3, 4, 5, 6, 7]]);
    fakeComposer();
    $left = 3;
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnSelf();
    Mail::shouldReceive('send')->andReturnUsing(function () use (&$left, $reply): void {
        if ($left-- <= 0) {
            throw smtpError(550, $reply, '"250/251/252"');
        }
    });
    Queue::fake();

    foreach (range(1, 15) as $i) {
        $customer = consenting();
        queuedMessage($customer);
        queuedMessage($customer);
    }

    $start = now();

    foreach (range(0, 30, 5) as $minute) {
        $this->travelTo($start->copy()->addMinutes($minute));
        app(MarketingDispatcher::class)->run();

        foreach (MarketingMessage::query()->where('status', 'sending')->orderBy('id')->pluck('id') as $id) {
            app()->call([new SendMarketingMessage((int) $id), 'handle']);
        }
    }

    expect(app(MarketingPause::class)->emailPausedUntil())->not->toBeNull()
        ->and(MarketingMessage::query()->where('status', 'failed')->count())->toBe(0)
        ->and(MarketingMessage::query()->where('status', 'sent')->count())->toBe(3)
        ->and(MarketingMessage::query()->whereNotNull('skip_reason')->count())->toBe(0)
        ->and(Customer::query()->whereNotNull('marketing_email_failed_at')->count())->toBe(0)
        ->and(Customer::query()->sum('marketing_email_failures'))->toEqual(0)
        ->and(MarketingConsent::query()->count())->toBe(0);
})->with([
    'Слишком много сообщений',
    'Hourly limit exceeded',
    'Domain example.test has exceeded the max emails per hour (100/100 (100%)) allowed. Message discarded.',
    'Sender rate limit exceeded',
    // Wording nobody can foresee: only the breaker stops it.
    'Requested action not taken (ref 17)',
]);

it('makes the rows held by a pause due again on «Возобновить сейчас» (ML-07)', function (): void {
    marketingSettings();
    fakeComposer();
    failMail(smtpError(451, 'Rate limit exceeded'));
    $message = sendOne(queuedMessage(consenting()));
    $scheduled = queuedMessage(consenting(), extra: ['not_before' => now()->addDays(2)]);
    expect($message->not_before->isFuture())->toBeTrue();

    app(MarketingPause::class)->resume(User::factory()->admin()->create());

    expect($message->fresh()->not_before)->toBeNull()->and($scheduled->fresh()->not_before)->not->toBeNull();
});

it('retries a greylisted mailbox without pausing (ML-07)', function (): void {
    marketingSettings();
    fakeComposer();
    failMail(smtpError(450, '4.2.2 Mailbox quota exceeded, try again later', '"250/251/252"'));
    $message = queuedMessage(consenting());

    foreach (range(1, MarketingDispatcher::MAX_ATTEMPTS) as $attempt) {
        sendOne($message);
    }

    expect($message->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and(app(MarketingPause::class)->emailPausedUntil())->toBeNull();
});

it('does not let deferred rows fill every run (ML-02, ML-22)', function (): void {
    marketingSettings(['email_per_hour' => 12, 'email_per_day' => 100]);
    Queue::fake();
    $composer = fakeComposer();
    $composer->result = new MarketingDeferred;
    $paused = queuedMessage(consenting());
    $other = queuedMessage(consenting());

    app(MarketingDispatcher::class)->run();
    app()->call([new SendMarketingMessage($paused->id), 'handle']);

    expect($paused->fresh()->not_before->isFuture())->toBeTrue()
        ->and(app(MarketingDispatcher::class)->run())->toBe(1)
        ->and($other->fresh()->status)->toBe(MarketingMessageStatus::Sending);
});

it('forgets the cache of its own settings group only (R2, N5)', function (): void {
    marketingSettings();
    config(['settings.cache.enabled' => true]);
    // The keys are built by the package, not by hand, so a change of their form fails here.
    $reengagement = app(SettingsCacheFactory::class)->build();
    $reengagement->put(app(ReengagementSettings::class)->refresh());
    $reengagement->put(app(LegalSettings::class)->refresh());
    expect($reengagement->get(ReengagementSettings::class))->not->toBeNull();

    app(ReengagementState::class)->write(['mailings_last_run_at' => now()->toIso8601String()]);

    expect($reengagement->get(ReengagementSettings::class))->toBeNull()
        ->and($reengagement->get(LegalSettings::class))->not->toBeNull();
});

it('pauses advertising mail after five server errors, then for a day (ML-07)', function (): void {
    marketingSettings();
    fakeComposer();
    failMail(smtpError(554, 'Transaction failed'));
    $pause = app(MarketingPause::class);
    $admin = User::factory()->admin()->create();

    foreach (range(1, 5) as $i) {
        sendOne(queuedMessage(consenting()));
    }

    expect($pause->emailPausedUntil()->diffInMinutes(now(), true))->toBeGreaterThan(58)
        ->and($pause->emailPausedUntil()->diffInMinutes(now(), true))->toBeLessThan(61)
        ->and(app(ReengagementSettings::class)->email_pause_reason)->toBe('errors')
        ->and($admin->notifications()->count())->toBe(1);

    $this->actingAs($admin);
    expect(MarketingPauseWidget::canView())->toBeTrue();
    Livewire::test(MarketingPauseWidget::class)->assertSee(__('reengagement.pause.widget'));

    // A rate limit again within a day: 24 hours.
    $this->travel(2)->hours();
    failMail(smtpError(451, 'Rate limit exceeded'));
    $message = sendOne(queuedMessage(consenting()));

    expect($message->status)->toBe(MarketingMessageStatus::Queued)
        ->and($pause->emailPausedUntil()->diffInHours(now(), true))->toBeGreaterThan(23);

    Livewire::test(ManageReengagementSettings::class)->callAction('resume');
    expect($pause->emailPausedUntil())->toBeNull();
});

it('leaves service mail alone while paused (ML-07)', function (): void {
    marketingSettings();
    app(MarketingPause::class)->pauseEmail(MarketingPauseReason::Limit);
    expect(app(MarketingPause::class)->emailPausedUntil())->not->toBeNull();
    $order = Order::factory()->create(['customer_email' => 'buyer@example.test']);

    // The path of an order confirmation: the queued notification job.
    SendMailNotification::dispatch($order->id, SendMailNotification::CUSTOMER_PLACED);

    Mail::assertSent(OrderPlacedCustomerMail::class, fn (OrderPlacedCustomerMail $mail): bool => $mail->hasTo('buyer@example.test'));
});

it('reads the replies of a mail server (ML-07)', function (Throwable $error, MailFailure $expected): void {
    expect(app(MailFailureClassifier::class)->classify($error))->toBe($expected);
})->with([
    [smtpError(550, '5.1.1 User unknown', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.2.2 Mailbox is over quota', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(552, '5.2.2 Mailbox full, quota exceeded', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.7.1 Recipient address rejected: Access denied by policy', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, 'Message was not accepted -- invalid mailbox. Local mailbox is unavailable: user is terminated', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.2.1 The email account that you tried to reach is disabled', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.2.1 The user you are trying to contact is receiving mail at a rate that prevents additional messages from being delivered', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(450, '4.2.2 Mailbox quota exceeded, try again later', '"250/251/252"'), MailFailure::Server],
    [smtpError(450, '4.2.1 The recipient has exceeded message rate limit. Try again later', '"250/251/252"'), MailFailure::Server],
    [smtpError(451, '4.7.1 Greylisted, please try again later', '"250/251/252"'), MailFailure::Server],
    [smtpError(451, '4.7.1 Greylisting in action, policy restriction, try again later', '"250/251/252"'), MailFailure::Server],
    [smtpError(452, '4.2.2 The email account that you tried to reach is over quota', '"250/251/252"'), MailFailure::Server],
    [smtpError(452, '4.5.3 Too many recipients', '"250/251/252"'), MailFailure::Limit],
    [smtpError(421, '4.7.0 Too many connections from your host', '"250"'), MailFailure::Limit],
    [smtpError(421, '4.7.0 Try again later, closing connection', '"250"'), MailFailure::Server],
    [smtpError(451, '4.7.1 Rate limit exceeded', '"250/251/252"'), MailFailure::Limit],
    [smtpError(451, 'Ratelimit exceeded for mailbox x. Try again later.', '"250/251/252"'), MailFailure::Server],
    [smtpError(550, '5.4.5 Daily user sending limit exceeded', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.4.5 Daily SMTP relay limit exceeded for customer', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Daily limit exceeded', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Hourly limit exceeded', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Domain example.test has exceeded the max emails per hour (100/100 (100%)) allowed. Message discarded.', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Message quota exceeded for this mailbox, try again later', '"250/251/252"'), MailFailure::Limit],
    [smtpError(554, '5.7.1 You have exceeded the limit of messages per hour', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.0 Outgoing mail limit reached', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Too many messages', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Too many emails sent, try again later', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Sender reputation is too low', '"250/251/252"'), MailFailure::Limit],
    [smtpError(554, '5.7.1 Service unavailable; Client host [1.2.3.4] blocked using zen.spamhaus.org', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Message rejected under suspicion of SPAM', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Message rejected under suspicion of SPAM', '"250"'), MailFailure::Limit],
    [smtpError(554, '5.7.1 Message rejected as spam by Content Filtering', '"250"'), MailFailure::Limit],
    [smtpError(550, 'spam message rejected', '"250"'), MailFailure::Limit],
    [smtpError(550, '5.7.1 Policy rejection on the target address', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.7.1 Rejected by policy', '"250/251/252"'), MailFailure::Limit],
    [smtpError(554, '5.7.1 Relay access denied', '"250/251/252"'), MailFailure::Server],
    [smtpError(550, 'Превышен лимит отправки писем', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Лимит писем в час превышен', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Превышено количество писем в час', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Слишком много писем, попробуйте позже', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Слишком много сообщений', '"250"'), MailFailure::Limit],
    [smtpError(451, 'Слишком много сообщений, попробуйте позже', '"250/251/252"'), MailFailure::Limit],
    [smtpError(550, 'Почтовый ящик получателя переполнен: превышена квота', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, 'Отправка писем заблокирована: подозрение на спам', '"250/251/252"'), MailFailure::Limit],
    [smtpError(552, '5.3.4 Message size exceeds fixed limit', '"250"'), MailFailure::Server],
    [smtpError(552, '5.2.3 Message size exceeds fixed maximum message size', '"354"'), MailFailure::Server],
    [smtpError(550, '5.7.1 Unauthenticated email is not accepted due to domain DMARC policy', '"354"'), MailFailure::Limit],
    [smtpError(550, '5.7.26 This mail is unauthenticated, which poses a security risk to the sender', '"354"'), MailFailure::Limit],
    [smtpError(554, '5.7.1 Message contains a separate attachment', '"354"'), MailFailure::Server],
    [smtpError(451, '4.3.0 Temporary system failure, integrate later', '"250"'), MailFailure::Server],
    [smtpError(250, 'OK', '"250"'), MailFailure::Ambiguous],
    [new TransportException('Connection could not be established with host "x".'), MailFailure::Temporary],
    [new TransportException('Connection to "x" timed out.'), MailFailure::Ambiguous],
    [smtpError(550, 'Requested action not taken', '"250/251/252"'), MailFailure::Recipient],
]);

it('sends a Telegram message with the buttons once and records it (ML-09, SB-09)', function (): void {
    marketingSettings(['ad_label' => 'Реклама <b>']);
    connectTelegramBot();
    fakeTelegramSend(91);
    fakeComposer();
    $customer = consenting(email: false, telegram: true);
    $message = queuedMessage($customer, MarketingChannel::Telegram);

    expect(sendOne($message)->status)->toBe(MarketingMessageStatus::Sent);
    $row = TelegramMessage::query()->sole();

    expect($row->kind->value)->toBe('marketing')->and($row->dedupe_key)->toBe($message->dedupe_key)->and($row->message_id)->toBe(91);
    Http::assertSent(function ($request): bool {
        $keyboard = $request['reply_markup']['inline_keyboard'];

        return str_starts_with($request['text'], 'Реклама &lt;b&gt;') && $request['parse_mode'] === 'HTML'
            && isset($keyboard[0][0]['web_app']) && $keyboard[1][0]['callback_data'] === 'mk:off';
    });
    Http::assertSentCount(1);
});

it('keeps a Telegram text inside 4096 characters (ML-09)', function (): void {
    $content = new MarketingContent('s', 'b', '<b>'.str_repeat('<а>', 3000).'</b>');

    expect(mb_strlen(app(TelegramMarketingMessage::class)->text($content)))->toBeLessThanOrEqual(4096);
});

it('defers the Telegram channel on 429 (ML-07)', function (): void {
    marketingSettings();
    connectTelegramBot();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 120]], 429)]);
    fakeComposer();

    $message = sendOne(queuedMessage(consenting(email: false, telegram: true), MarketingChannel::Telegram));

    expect($message->status)->toBe(MarketingMessageStatus::Queued)
        ->and($message->not_before->isFuture())->toBeTrue()
        ->and(app(MarketingPause::class)->telegramPausedUntil())->not->toBeNull();
    Queue::fake();
    expect(app(MarketingDispatcher::class)->run())->toBe(0);
});

it('keeps one message per N days for a customer (ML-05)', function (): void {
    marketingSettings(['customer_interval_days' => 3]);
    $sent = consenting();
    queuedMessage($sent)->forceFill(['status' => 'sent', 'sent_at' => now()->subDays(2)])->save();
    $old = consenting();
    queuedMessage($old)->forceFill(['status' => 'sent', 'sent_at' => now()->subDays(4)])->save();
    $queued = consenting();
    queuedMessage($queued);

    expect(app(FrequencyCap::class)->blocked([$sent->id, $old->id, $queued->id]))->toEqualCanonicalizing([$sent->id, $queued->id])
        ->and(array_map(fn (MarketingMessageKind $k): int => $k->planOrder(), [MarketingMessageKind::ChainWelcome, MarketingMessageKind::AbandonedCart, MarketingMessageKind::ChainRepeat, MarketingMessageKind::ChainWinback]))->toBe([1, 2, 3, 4]);

    marketingSettings(['customer_interval_days' => 0]);
    expect(app(FrequencyCap::class)->blocked([$sent->id]))->toBe([]);
});

it('creates hidden system links that staff cannot change (ML-10)', function (): void {
    $links = app(SystemLinks::class);
    $link = $links->forKind(MarketingMessageKind::AbandonedCart, MarketingChannel::Email, '/cart?from=reminder');
    $again = $links->forKind(MarketingMessageKind::AbandonedCart, MarketingChannel::Email, '/cart?from=reminder');
    $admin = User::factory()->admin()->create();

    expect($again->id)->toBe($link->id)->and($link->is_system)->toBeTrue()
        ->and($link->utm())->toBe(['utm_source' => 'email', 'utm_medium' => 'reminder', 'utm_campaign' => 'abandoned_cart'])
        ->and($admin->can('update', $link))->toBeFalse()->and($admin->can('delete', $link))->toBeFalse()
        ->and(fn () => app(PromoLinkSaver::class)->save($link, ['target_type' => 'url']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $links->forKind(MarketingMessageKind::ChainWelcome, MarketingChannel::Email, 'https://evil.example'))->toThrow(InvalidArgumentException::class);

    $this->get('/go/'.$link->slug)->assertRedirect();
    expect((int) PromoLink::query()->find($link->id)->stats()->sum('clicks'))->toBe(1);
});

it('counts the first order after a message (ML-10)', function (): void {
    marketingSettings(['attribution_days' => 7]);
    $customer = consenting();
    $message = queuedMessage($customer);
    $message->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
    $this->travel(1)->days();
    $order = Order::factory()->create(['customer_id' => $customer->id]);
    Order::factory()->create(['customer_id' => $customer->id, 'created_at' => now()->addHour()]);

    expect(app(MessageAttribution::class)->run())->toBe(1)->and($message->fresh()->order_id)->toBe($order->id);
});

it('lists the log for mailings.view only, with the name only for customers.view (ML-11)', function (): void {
    marketingSettings();
    $customer = consenting(attributes: ['name' => 'Имя Секретное']);
    $message = queuedMessage($customer);

    $this->actingAs(staffWith(['dashboard.view', 'mailings.view']));
    expect(MarketingMessageResource::canAccess())->toBeTrue();
    Livewire::test(ListMarketingMessages::class)->assertCanSeeTableRecords([$message])
        ->assertDontSee('Имя Секретное')->assertDontSee($customer->email)
        ->assertSee(__('reengagement.log.customer_number', ['id' => $customer->id]));

    $this->actingAs(staffWith(['dashboard.view', 'customers.view']));
    expect(MarketingMessageResource::canAccess())->toBeFalse();

    marketingSettings(['mailings_enabled' => false]);
    $this->actingAs(User::factory()->admin()->create());
    expect(MarketingMessageResource::canAccess())->toBeFalse();
});

it('prunes the log older than the term in chunks (ML-11)', function (): void {
    marketingSettings(['log_retention_months' => 12]);
    $old = queuedMessage(consenting());
    $young = queuedMessage(consenting());
    DB::table('marketing_messages')->where('id', $old->id)->update(['created_at' => now()->subMonths(13)]);

    expect(app(MarketingRetention::class)->messages(microtime(true) + 10))->toBe(1)
        ->and(MarketingMessage::query()->pluck('id')->all())->toBe([$young->id]);
});

it('sends no other mail than advertising from this queue (SB-02)', function (): void {
    marketingSettings();
    fakeComposer();
    sendOne(queuedMessage(consenting()));

    Mail::assertNotSent(OrderPlacedCustomerMail::class);
});

/** A mailer that refuses the recipient while `$refuse` is true. */
function refusingMailer(bool &$refuse): void
{
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnSelf();
    Mail::shouldReceive('send')->andReturnUsing(function () use (&$refuse): void {
        if ($refuse) {
            throw smtpError(550, 'User unknown', '"250/251/252"');
        }
    });
}

it('pauses when half of the last attempts are refusals, in no particular run (ML-07, P1)', function (): void {
    marketingSettings();
    fakeComposer();
    $refuse = false;
    refusingMailer($refuse);
    $pause = app(MarketingPause::class);

    foreach (range(1, 4) as $pair) {
        $refuse = true;
        sendOne(queuedMessage(consenting()));
        $refuse = false;
        sendOne(queuedMessage(consenting()));
    }

    expect($pause->emailPausedUntil())->toBeNull();

    $refuse = true;
    $last = sendOne(queuedMessage(consenting()));

    expect($pause->emailPausedUntil())->not->toBeNull()
        ->and($last->skip_reason)->toBeNull()
        ->and(MarketingMessage::query()->where('status', 'queued')->whereNotNull('skip_reason')->count())->toBe(0);
});

it('confirms a refusal of an earlier worker run only by two deliveries (ML-07, P2)', function (): void {
    marketingSettings();
    fakeComposer();
    $refuse = true;
    refusingMailer($refuse);
    $customer = consenting();
    $row = sendOne(queuedMessage($customer));

    app()->forgetInstance(RefusalMemory::class);
    $refuse = false;
    sendOne(queuedMessage(consenting()));

    expect($row->fresh()->status)->toBe(MarketingMessageStatus::Queued)
        ->and($customer->fresh()->marketing_email_failures)->toBe(0);

    sendOne(queuedMessage(consenting()));

    expect($row->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and($customer->fresh()->marketing_email_failures)->toBe(1);
});

it('counts a row for the breaker once, whatever its retries (ML-07, P3)', function (): void {
    marketingSettings();
    fakeComposer();
    $refuse = true;
    refusingMailer($refuse);
    $rows = [queuedMessage(consenting()), queuedMessage(consenting())];

    foreach (range(1, MarketingDispatcher::MAX_ATTEMPTS) as $attempt) {
        foreach ($rows as $row) {
            sendOne($row);
        }
    }

    $settings = app(ReengagementSettings::class)->refresh();
    expect($settings->email_refusal_streak)->toBe(2)
        ->and($settings->email_recent_outcomes)->toBe('11')
        ->and(app(MarketingPause::class)->emailPausedUntil())->toBeNull();
});

it('counts on top of what is in the database and holds nothing against an address during a pause (ML-07, P4)', function (): void {
    marketingSettings();
    fakeComposer();
    // Another worker has counted four errors since this one read the settings.
    app(ReengagementSettings::class)->refresh();
    DB::table('settings')->where('group', 'reengagement')->where('name', 'email_error_streak')->update(['payload' => '4']);
    app(MarketingPause::class)->serverError();
    expect(app(MarketingPause::class)->emailPausedUntil())->not->toBeNull();

    app(ReengagementState::class)->write(['email_paused_until' => null]);
    // Another worker pauses while this message is on its way to the server.
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnSelf();
    Mail::shouldReceive('send')->andReturnUsing(function (): void {
        DB::table('settings')->where('group', 'reengagement')->where('name', 'email_paused_until')
            ->update(['payload' => json_encode(now()->addHour()->toIso8601String())]);

        throw smtpError(550, 'User unknown', '"250/251/252"');
    });
    $row = sendOne(queuedMessage(consenting()));

    expect($row->status)->toBe(MarketingMessageStatus::Queued)
        ->and($row->skip_reason)->toBeNull();
});

it('marks no address while the share of refusals in the window is high (ML-07, SB-12)', function (): void {
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 5000]);
    fakeComposer();
    $refuse = true;
    refusingMailer($refuse);
    $refused = array_map(fn (): MarketingMessage => sendOne(queuedMessage(consenting())), range(1, MarketingPause::HOLD_REFUSALS));
    $refuse = false;
    $deliver = fn () => sendOne(queuedMessage(consenting()));

    $deliver();
    $deliver();

    expect(Customer::query()->sum('marketing_email_failures'))->toEqual(0)
        ->and($refused[0]->fresh()->status)->toBe(MarketingMessageStatus::Queued);

    // Deliveries push the refusals out of the window of the last ten attempts.
    for ($i = 0; $i < MarketingPause::WINDOW; $i++) {
        $deliver();
    }

    expect($refused[0]->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and(Customer::query()->sum('marketing_email_failures'))->toEqual(MarketingPause::HOLD_REFUSALS);
});

it('marks at most two addresses when every second letter is refused, then pauses (ML-07, SB-12)', function (): void {
    marketingSettings(['email_per_hour' => 500, 'email_per_day' => 5000]);
    fakeComposer();
    $refuse = false;
    refusingMailer($refuse);
    $pause = app(MarketingPause::class);

    for ($pair = 0; $pair < 10 && $pause->emailPausedUntil() === null; $pair++) {
        $refuse = true;
        sendOne(queuedMessage(consenting()));
        $refuse = false;

        if ($pause->emailPausedUntil() === null) {
            sendOne(queuedMessage(consenting()));
        }
    }

    // ML-07: the next delivery confirms a refusal; from the third one in the window nothing is held against anybody.
    expect($pause->emailPausedUntil())->not->toBeNull()
        ->and((int) Customer::query()->sum('marketing_email_failures'))->toBe(2);
});
