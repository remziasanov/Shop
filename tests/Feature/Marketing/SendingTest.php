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
    $admin = User::factory()->admin()->create();
    Queue::fake();
    $history = [];

    foreach (range(1, 6) as $cycle) {
        app(MarketingDispatcher::class)->run();

        foreach (MarketingMessage::query()->where('status', 'sending')->orderBy('id')->pluck('id') as $id) {
            app()->call([new SendMarketingMessage((int) $id), 'handle']);
        }

        $history[] = $healthy->fresh()->status->value;
        app(MarketingPause::class)->resume($admin);
        // The first run follows soon after the pause; the later ones on the next days.
        $this->travelTo($cycle === 1 ? now()->addMinutes(10) : now()->addDay()->setTime(12, 0));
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

it('marks a refused recipient without the address in the error (ML-06, SB-12)', function (): void {
    marketingSettings();
    fakeComposer();
    $customer = consenting();
    failMail(smtpError(550, 'User '.$customer->email.' unknown', '"250/251/252"'));

    $message = sendOne(queuedMessage($customer));
    sendOne(queuedMessage($customer));

    expect($message->status)->toBe(MarketingMessageStatus::Failed)
        ->and($message->skip_reason)->toBe(MarketingSkipReason::RecipientRejected)
        ->and($message->error)->not->toContain($customer->email)
        ->and($customer->fresh()->marketing_email_failed_at)->not->toBeNull();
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
    [smtpError(421, 'Too many connections'), MailFailure::Limit],
    [smtpError(450, 'Message limit exceeded'), MailFailure::Limit],
    [smtpError(550, 'Blocked by policy: spam'), MailFailure::Limit],
    [smtpError(554, 'Too many messages'), MailFailure::Limit],
    [smtpError(550, 'No such user', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.2.2 Mailbox is over quota', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.7.1 Recipient address rejected: Access denied by policy', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, '5.1.1 Mailbox unavailable for a separate domain', '"250/251/252"'), MailFailure::Recipient],
    [smtpError(550, 'Sender rate limit exceeded', '"250/251/252"'), MailFailure::Limit],
    [smtpError(554, 'Relay access denied', '"250/251/252"'), MailFailure::Server],
    [smtpError(451, 'Separate queue, try later'), MailFailure::Server],
    [smtpError(451, 'Try later'), MailFailure::Server],
    [smtpError(554, 'Transaction failed'), MailFailure::Server],
    [new TransportException('Connection could not be established with host "x".'), MailFailure::Temporary],
    [new TransportException('Connection to "x" timed out.'), MailFailure::Ambiguous],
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
