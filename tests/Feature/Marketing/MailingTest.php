<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Enums\MarketingConsentSource;
use App\Enums\MarketingMessageStatus;
use App\Enums\MarketingSkipReason;
use App\Exceptions\MailingException;
use App\Filament\Pages\Settings\ManageReengagementSettings;
use App\Filament\Resources\Mailings\MailingResource;
use App\Filament\Resources\Mailings\Pages\CreateMailing;
use App\Filament\Resources\Mailings\Pages\EditMailing;
use App\Filament\Resources\Mailings\Pages\ListMailings;
use App\Filament\Resources\Mailings\Pages\ViewMailing;
use App\Jobs\PrepareMailing;
use App\Jobs\SendMarketingMessage;
use App\Mail\MarketingMail;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerStat;
use App\Models\Mailing;
use App\Models\MailTemplate;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoLink;
use App\Models\Role;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Demo\DemoMarketingSeeder;
use App\Services\Marketing\ConsentService;
use App\Services\Marketing\Mailings\MailingFigures;
use App\Services\Marketing\Mailings\MailingMaintenance;
use App\Services\Marketing\Mailings\MailingPreparer;
use App\Services\Marketing\Mailings\MailingRecipients;
use App\Services\Marketing\Mailings\MailingSaver;
use App\Services\Marketing\Mailings\MailingService;
use App\Services\Marketing\Mailings\MailingTester;
use App\Services\Marketing\Mailings\MailingUrls;
use App\Services\Marketing\MarketingDispatcher;
use App\Services\Marketing\MarketingRetention;
use App\Services\Segments\SegmentService;
use App\Settings\ReengagementSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/telegram_staff.php';
require_once __DIR__.'/../../Support/variants.php';

/*
 * ML-13…ML-23: one-off mailings, from the draft to the figures.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-23 12:00:00');
    Mail::fake();
    marketingSettings(['customer_interval_days' => 0]);
});

function mailingAdmin(): User
{
    return User::factory()->admin()->create();
}

/** @param  array<string, mixed>  $data */
function draftMailing(array $data = [], ?User $actor = null): Mailing
{
    static $number = 0;

    return app(MailingSaver::class)->save($actor ?? mailingAdmin(), null, $data + [
        'name' => 'Новинки', 'code' => 'news-'.(++$number), 'channels' => ['email'], 'audience' => 'all',
        'subject' => 'Привет, {name}', 'body' => 'Здравствуйте, {name}! Загляните в [каталог](/catalog).',
        'promo_mode' => 'none', 'exclude_recent_days' => 7,
    ]);
}

/** Saves a draft, marks the test send and starts it (the sync queue prepares it at once). */
function startedMailing(array $data = [], ?User $actor = null): Mailing
{
    $actor ??= mailingAdmin();
    $mailing = draftMailing($data, $actor);
    $mailing->forceFill(['test_sent_at' => now()])->save();
    app(MailingService::class)->start($actor, $mailing, true);

    return $mailing->fresh();
}

/** Sends every queued row of the mailing as `shop:mailings` and its jobs would. */
function sendMailingRows(Mailing $mailing): void
{
    foreach (MarketingMessage::query()->where('mailing_id', $mailing->id)->where('status', 'queued')->orderBy('id')->get() as $row) {
        DB::table('marketing_messages')->where('id', $row->id)->update(['status' => 'sending', 'claimed_at' => now()]);
        app()->call([new SendMarketingMessage($row->id), 'handle']);
    }
}

it('has no mailings while the feature is off (ML-13)', function (): void {
    marketingSettings(['mailings_enabled' => false]);
    $admin = mailingAdmin();
    $this->actingAs($admin);

    $this->get('/admin/mailings')->assertNotFound();
    expect(MailingResource::canViewAny())->toBeFalse()
        ->and(fn () => draftMailing([], $admin))->toThrow(AuthorizationException::class);
});

it('separates the rights of a draft and of a start (ML-13, NF-116)', function (): void {
    $manager = User::factory()->create();
    $manager->forceFill(['role_id' => Role::query()->where('code', 'manager')->value('id')])->save();
    consenting();
    $mailing = draftMailing([], $manager);
    $mailing->forceFill(['test_sent_at' => now()])->save();

    expect(fn () => app(MailingService::class)->start($manager, $mailing, true))->toThrow(AuthorizationException::class)
        ->and(fn () => app(MailingService::class)->delete($manager, $mailing))->toThrow(AuthorizationException::class)
        ->and($manager->can('send', $mailing))->toBeFalse()
        ->and($manager->can('update', $mailing))->toBeTrue();

    $this->actingAs($manager);
    Livewire::test(ViewMailing::class, ['record' => $mailing->id])
        ->assertActionHidden('start')->assertActionHidden('delete')->assertActionVisible('test');
});

it('forbids the pages to a person without mailings.view (ML-13)', function (): void {
    $role = Role::query()->create(['name' => 'Без рассылок', 'code' => 'nomail', 'is_system' => false]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->id])->save();
    $mailing = draftMailing();

    $this->actingAs($user)->get('/admin/mailings/'.$mailing->id)->assertForbidden();
});

it('refuses unknown variables, outside links, javascript and promo variables without a code (ML-15, ML-18, ML-19)', function (array $data, string $field): void {
    try {
        draftMailing($data);
        $this->fail('Saved.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'variable' => [['body' => 'Ваш {password}'], 'body'],
    'variable in subject' => [['subject' => '{secret}'], 'subject'],
    'outside link' => [['body' => '[сюда](https://evil.example/x)'], 'body'],
    'javascript' => [['body' => '[сюда](javascript:alert(1))'], 'body'],
    'mailto' => [['body' => '[сюда](mailto:a@b.example)'], 'body'],
    'protocol relative' => [['body' => '[сюда](//evil.example)'], 'body'],
    'backslash button' => [['button_text' => 'Да', 'button_url' => '/\\evil.example'], 'button_url'],
    'button without url' => [['button_text' => 'Да'], 'button_text'],
    'variable in link' => [['body' => '[a](/catalog/{name})'], 'body'],
    'heading one' => [['body' => '# Крупно'], 'body'],
    'telegram list' => [['channels' => ['telegram'], 'telegram_body' => "- a\n- b"], 'telegram_body'],
    'telegram too long' => [['channels' => ['telegram'], 'telegram_body' => str_repeat('{name} ', 140)], 'telegram_body'],
    'promo without code' => [['body' => 'Код {promo_code}'], 'promo_mode'],
    'bad code' => [['code' => 'Есть пробел'], 'code'],
    'bad percent' => [['promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '150', 'days' => 10]], 'promo_params.value'],
]);

it('accepts own and allowed external links only (ML-18)', function (): void {
    config(['app.url' => 'https://shop.example.test']);
    marketingSettings(['allowed_link_hosts' => ['partner.example']]);
    $urls = app(MailingUrls::class);

    expect($urls->normalize('/catalog?x=1'))->toBe('/catalog?x=1')
        ->and($urls->normalize('https://shop.example.test/page/a'))->toBe('/page/a')
        ->and($urls->normalize('https://SHOP.example.test:443/x'))->toBe('/x')
        ->and($urls->normalize('https://partner.example/sale'))->toBe('https://partner.example/sale')
        ->and($urls->normalize('http://partner.example/sale'))->toBeNull()
        ->and($urls->normalize('https://partner.example:8443/sale'))->toBeNull()
        ->and($urls->normalize('https://user@partner.example/sale'))->toBeNull()
        ->and($urls->normalize('https://partner.example.evil.example/'))->toBeNull()
        ->and($urls->normalize('https://evil.example\\@partner.example/'))->toBeNull()
        ->and($urls->normalize('https://shop.example.test.evil.example/'))->toBeNull()
        ->and($urls->normalize('ftp://partner.example/'))->toBeNull();
});

it('keeps HTML, template code and markup in the name inert (ML-15, NF-120)', function (): void {
    $customer = consenting(attributes: ['name' => '<b>x</b> [y](https://evil.example) {promo_code} {{ 1 }}']);
    $mailing = startedMailing(['body' => "<script>alert(1)</script> {{ config('app.key') }}\n\nПривет, {name}"]);
    sendMailingRows($mailing);
    Mail::assertSent(MarketingMail::class, function (MarketingMail $mail) use ($customer): bool {
        $html = $mail->render();

        return $mail->hasTo($customer->email)
            && ! str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;')
            && str_contains($html, "{{ config('app.key') }}") && ! str_contains($html, config('app.key'))
            && str_contains($html, '&lt;b&gt;x&lt;/b&gt;') && str_contains($html, '{promo_code}')
            && ! str_contains($html, 'href="https://evil.example');
    });
});

it('makes a snapshot of consenting customers only and skips who got a mailing lately (ML-16, ML-17)', function (): void {
    $yes = consenting();
    $no = consenting(email: false);
    $blocked = consenting(attributes: ['is_blocked' => true]);
    $unconfirmed = consenting(attributes: ['email_verified_at' => null]);
    $undeliverable = consenting();
    $undeliverable->forceFill(['marketing_email_failed_at' => now()])->save();
    $recent = consenting();
    queuedMessage($recent)->forceFill(['status' => 'sent', 'sent_at' => now()->subDays(2)])->save();

    $mailing = startedMailing();

    expect($mailing->status)->toBe(MailingStatus::Sending)
        ->and($mailing->recipients_count)->toBe(1)
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->pluck('customer_id')->all())->toBe([$yes->id])
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->value('dedupe_key'))->toBe('mailing:'.$mailing->id.':'.$yes->id.':email');
});

it('writes one row per channel and takes the segment as it is built now (ML-16, SG-05)', function (): void {
    marketingSettings(['segments_enabled' => true]);
    $admin = mailingAdmin();
    $both = consenting(telegram: true);
    consenting();
    $segment = app(SegmentService::class)->save($admin, null, ['name' => 'Telegram', 'conditions' => [['type' => 'has_telegram', 'value' => true]]]);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing(['channels' => ['email', 'telegram'], 'telegram_body' => 'Привет', 'audience' => 'segment', 'segment_id' => $segment->id], $admin);

    expect(MarketingMessage::query()->where('mailing_id', $mailing->id)->orderBy('channel')->pluck('customer_id', 'channel')->all())
        ->toBe(['email' => $both->id, 'telegram' => $both->id]);
});

it('goes back to the drafts when the segment cannot be built (ML-16, SG-03)', function (): void {
    marketingSettings(['segments_enabled' => true]);
    $segment = CustomerSegment::factory()->create(['conditions' => [['type' => 'group', 'group_ids' => [999999]]]]);
    consenting();
    $mailing = draftMailing(['audience' => 'segment', 'segment_id' => $segment->id]);
    $mailing->forceFill(['test_sent_at' => now()])->save();

    expect(fn () => app(MailingService::class)->start(mailingAdmin(), $mailing, true))->toThrow(MailingException::class)
        ->and($mailing->fresh()->status)->toBe(MailingStatus::Draft);
});

it('refuses a start without the test send and a fourth active mailing (ML-16, ML-20)', function (): void {
    consenting();
    $admin = mailingAdmin();
    $mailing = draftMailing([], $admin);

    expect(fn () => app(MailingService::class)->start($admin, $mailing, true))->toThrow(MailingException::class)
        ->and(fn () => app(MailingService::class)->start($admin, $mailing, false))->toThrow(MailingException::class);

    Queue::fake([PrepareMailing::class]);
    Mailing::factory()->count(3)->create()->each(fn (Mailing $other) => $other->forceFill(['status' => 'sending'])->save());
    $mailing->forceFill(['test_sent_at' => now()])->save();

    expect(app(MailingService::class)->startProblems($mailing))->toContain(__('mailings.errors.too_many_active', ['max' => 3]));
    expect(fn () => app(MailingService::class)->start($admin, $mailing, true))->toThrow(MailingException::class);
});

it('repeats a cut preparation without duplicate recipients or codes (ML-16, ML-23)', function (): void {
    Queue::fake([PrepareMailing::class]);
    foreach (range(1, 3) as $i) {
        consenting(telegram: true);
    }

    $mailing = startedMailing(['channels' => ['email', 'telegram'], 'telegram_body' => 'Код {promo_code} [сюда](/catalog)', 'body' => 'Код {promo_code} [сюда](/catalog)', 'promo_mode' => 'personal',
        'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14]]);
    $preparer = app(MailingPreparer::class);
    $token = $mailing->prepare_state['token'];

    // One step at a time, then the last state is replayed.
    $preparer->step($mailing->id, $token, 0);
    $preparer->step($mailing->id, $token, 0);
    $preparer->step($mailing->id, $token, 0);
    $mailing->refresh()->forceFill(['prepare_state' => ['token' => $token, 'step' => 'segment', 'beat' => now()->toIso8601String()]])->save();
    while ($preparer->step($mailing->id, $token, microtime(true) + 5) !== null);

    expect($mailing->fresh()->status)->toBe(MailingStatus::Sending)
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->count())->toBe(6)
        ->and(PromoCode::query()->whereNotNull('customer_id')->count())->toBe(3)
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->whereNull('promo_code_id')->count())->toBe(0)
        ->and(PromoLink::query()->where('mailing_id', $mailing->id)->count())->toBe(2);
});

it('revives a preparation that lost its job and gives up after five tries (ML-16)', function (): void {
    Queue::fake();
    consenting();
    $mailing = startedMailing();
    expect($mailing->status)->toBe(MailingStatus::Preparing);
    $token = $mailing->prepare_state['token'];

    $this->travel(20)->minutes();
    expect(app(MailingMaintenance::class)->revive())->toBe(1)
        ->and($mailing->fresh()->prepare_state['token'])->not->toBe($token)
        // The old chain stops at once.
        ->and(app(MailingPreparer::class)->step($mailing->id, $token, microtime(true) + 5))->toBeNull()
        ->and(MarketingMessage::query()->count())->toBe(0);

    foreach (range(1, 5) as $i) {
        $this->travel(20)->minutes();
        app(MailingMaintenance::class)->revive();
    }

    expect($mailing->fresh()->status)->toBe(MailingStatus::Draft)->and($mailing->fresh()->prepare_state['error'])->not->toBeEmpty();
});

it('keeps preparing rows out of the queue run (ML-22)', function (): void {
    Queue::fake();
    consenting();
    $mailing = startedMailing(['code' => 'slow']);
    queuedMessage(consenting(), extra: ['mailing_id' => $mailing->id]);

    expect(app(MarketingDispatcher::class)->run())->toBe(0);
});

it('does not send to a customer who revoked consent after the snapshot (ML-06, ML-23)', function (): void {
    $customer = consenting();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing();
    app(ConsentService::class)->revoke($customer, MarketingChannel::Email, MarketingConsentSource::Account);
    sendMailingRows($mailing);

    Mail::assertNothingSent();
    expect(MarketingMessage::query()->where('mailing_id', $mailing->id)->value('skip_reason'))->toBe(MarketingSkipReason::NoConsent);
});

it('replaces the links with system links with the labels of the mailing (ML-10, ML-18)', function (): void {
    marketingSettings(['allowed_link_hosts' => ['partner.example']]);
    config(['app.url' => 'https://shop.example.test']);
    consenting();
    $product = sellable(['stock_qty' => 3]);
    $mailing = startedMailing([
        'code' => 'sale', 'body' => '[каталог](/catalog), [партнёр](https://partner.example/a?b=1) и ещё раз [тут](https://shop.example.test/catalog)',
        'button_text' => 'Смотреть', 'button_url' => '/catalog', 'product_ids' => [$product->id],
    ]);

    $links = PromoLink::query()->where('mailing_id', $mailing->id)->orderBy('id')->get();
    expect($links->pluck('slug')->all())->toBe(['m'.$mailing->id.'-1', 'm'.$mailing->id.'-2', 'm'.$mailing->id.'-3'])
        ->and($links->pluck('is_system')->unique()->all())->toBe([true])
        ->and($links[0]->utm())->toBe(['utm_source' => 'email', 'utm_medium' => 'mailing', 'utm_campaign' => 'sale']);

    sendMailingRows($mailing);
    Mail::assertSent(MarketingMail::class, function (MarketingMail $mail) use ($mailing): bool {
        $html = $mail->render();

        return substr_count($html, '/go/m'.$mailing->id.'-1') >= 2 && str_contains($html, '/go/m'.$mailing->id.'-2')
            && str_contains($html, '/go/m'.$mailing->id.'-3') && ! str_contains($html, 'href="https://partner.example');
    });

    $external = $links->firstWhere('target_url', 'https://partner.example/a?b=1');
    $this->get('/go/'.$external->slug)->assertRedirect('https://partner.example/a?b=1&utm_source=email&utm_medium=mailing&utm_campaign=sale');

    // A host taken off the list is no longer a destination.
    marketingSettings(['allowed_link_hosts' => []]);
    $this->get('/go/'.$external->slug)->assertRedirect(route('catalog.index'));
});

it('never leads an ordinary promo link outside the shop (ML-18, PM-22)', function (): void {
    marketingSettings(['allowed_link_hosts' => ['partner.example']]);
    $link = PromoLink::factory()->create(['target_type' => 'url', 'target_url' => 'https://partner.example/x']);

    $this->get('/go/'.$link->slug)->assertRedirect(route('catalog.index'));
});

it('switches the links off 90 days after the end (ML-18, NF-117)', function (): void {
    consenting();
    $mailing = startedMailing();
    sendMailingRows($mailing);
    app(MailingMaintenance::class)->complete();
    $link = PromoLink::query()->where('mailing_id', $mailing->id)->firstOrFail();

    $this->travel(89)->days();
    Artisan::call('shop:cleanup');
    expect($link->fresh()->is_active)->toBeTrue();
    $this->travel(2)->days();
    Artisan::call('shop:cleanup');
    expect($link->fresh()->is_active)->toBeFalse();
});

it('issues a personal code shared by both channels and releases it when nothing goes out (ML-19)', function (): void {
    $customer = consenting(telegram: true);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([
        'channels' => ['email', 'telegram'], 'body' => 'Ваш код {promo_code} до {promo_until}', 'telegram_body' => 'Код',
        'promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14],
    ]);
    $codes = MarketingMessage::query()->where('mailing_id', $mailing->id)->pluck('promo_code_id')->unique();
    $code = PromoCode::query()->findOrFail($codes->first());

    expect($codes)->toHaveCount(1)->and($code->customer_id)->toBe($customer->id)->and($code->is_active)->toBeTrue();

    app(MailingService::class)->cancel(mailingAdmin(), $mailing);
    expect($code->fresh()->is_active)->toBeFalse()
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->pluck('status')->unique()->all())->toBe([MarketingMessageStatus::Cancelled])
        ->and($mailing->fresh()->status)->toBe(MailingStatus::Cancelled);
});

it('keeps the code of a message that went when the rest is cancelled (ML-22)', function (): void {
    $first = consenting();
    $second = consenting();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing(['promo_mode' => 'personal', 'promo_params' => ['type' => 'fixed', 'value' => '100', 'days' => 14]]);
    $row = MarketingMessage::query()->where('mailing_id', $mailing->id)->where('customer_id', $first->id)->firstOrFail();
    DB::table('marketing_messages')->where('id', $row->id)->update(['status' => 'sent']);
    app(MailingService::class)->cancel(mailingAdmin(), $mailing);

    expect(PromoCode::query()->where('customer_id', $first->id)->value('is_active'))->toBeTruthy()
        ->and(PromoCode::query()->where('customer_id', $second->id)->value('is_active'))->toBeFalsy();
});

it('skips a shared code that is over (ML-19)', function (): void {
    consenting();
    $code = PromoCode::factory()->create(['is_active' => true]);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing(['promo_mode' => 'shared', 'promo_code_id' => $code->id]);
    $code->forceFill(['is_active' => false])->save();
    sendMailingRows($mailing);

    Mail::assertNothingSent();
    expect(MarketingMessage::query()->where('mailing_id', $mailing->id)->value('skip_reason'))->toBe(MarketingSkipReason::PromoUnavailable);
});

it('stops taken and untaken rows on pause and goes on after resume (ML-22)', function (): void {
    consenting();
    consenting();
    $admin = mailingAdmin();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([], $admin);
    $taken = MarketingMessage::query()->where('mailing_id', $mailing->id)->orderBy('id')->firstOrFail();
    DB::table('marketing_messages')->where('id', $taken->id)->update(['status' => 'sending', 'claimed_at' => now()]);
    app(MailingService::class)->pause($admin, $mailing);
    app()->call([new SendMarketingMessage($taken->id), 'handle']);

    Mail::assertNothingSent();
    expect($taken->fresh()->status)->toBe(MarketingMessageStatus::Queued)
        ->and(app(MarketingDispatcher::class)->run())->toBe(0);

    app(MailingService::class)->resume($admin, $mailing);
    expect($taken->fresh()->not_before)->toBeNull()->and(app(MarketingDispatcher::class)->run())->toBeGreaterThan(0);
});

it('keeps a cancelled row cancelled whatever its running job decides (ML-22)', function (): void {
    consenting();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing();
    $row = MarketingMessage::query()->where('mailing_id', $mailing->id)->firstOrFail();
    DB::table('marketing_messages')->where('id', $row->id)->update(['status' => 'cancelled']);
    app()->call([new SendMarketingMessage($row->id), 'handle']);

    expect($row->fresh()->status)->toBe(MarketingMessageStatus::Cancelled);
    Mail::assertNothingSent();
});

it('refuses to change a started mailing, also by a direct request (ML-14, ML-23)', function (): void {
    consenting();
    $admin = mailingAdmin();
    $mailing = startedMailing([], $admin);

    expect(fn () => app(MailingSaver::class)->save($admin, $mailing, ['name' => 'x', 'code' => 'x', 'channels' => ['email']]))
        ->toThrow(MailingException::class);
    $this->actingAs($admin)->get('/admin/mailings/'.$mailing->id.'/edit')->assertForbidden();
    expect(fn () => app(MailingService::class)->delete($admin, $mailing))->toThrow(MailingException::class);

    $copy = app(MailingService::class)->copy($admin, $mailing);
    expect($copy->status)->toBe(MailingStatus::Draft)->and($copy->code)->toBe($mailing->code.'-2')->and($copy->test_sent_at)->toBeNull();
});

it('reports a conflict of two editors and asks for a new test after a change (ML-14, ML-20)', function (): void {
    $admin = mailingAdmin();
    $mailing = draftMailing([], $admin);
    $mailing->forceFill(['test_sent_at' => now()])->save();
    $data = ['name' => 'Новинки', 'code' => $mailing->code, 'channels' => ['email'], 'subject' => 'Другая', 'body' => 'Текст', 'version' => $mailing->version];
    $saved = app(MailingSaver::class)->save($admin, $mailing, $data);

    expect($saved->test_sent_at)->toBeNull()->and($saved->version)->toBe($mailing->version + 1)
        ->and(fn () => app(MailingSaver::class)->save($admin, $saved, $data))->toThrow(MailingException::class, __('mailings.errors.conflict'));
});

it('sends a test to the staff member only, ten an hour, with nothing in the journal (ML-20)', function (): void {
    staffBot();
    fakeTelegramSend();
    $admin = mailingAdmin();
    TelegramAccount::factory()->chatStarted()->create()->forceFill(['user_id' => $admin->id])->save();
    $mailing = draftMailing(['channels' => ['email', 'telegram'], 'telegram_body' => 'Привет, [каталог](/catalog)'], $admin);
    $sent = app(MailingTester::class)->send($admin, $mailing);

    Mail::assertSent(MarketingMail::class, fn (MarketingMail $mail): bool => $mail->hasTo($admin->email)
        && str_starts_with($mail->marketing->subject, '[Проба]') && ! str_contains($mail->render(), '/go/'));
    expect($sent['email'])->toBeTrue()
        ->and(MarketingMessage::query()->count())->toBe(0)
        ->and($mailing->fresh()->test_sent_at)->not->toBeNull()
        ->and(AdminAuditEntry::query()->where('action', AuditAction::MailingTestSent->value)->count())->toBe(1);

    foreach (range(2, 10) as $i) {
        app(MailingTester::class)->send($admin, $mailing);
    }

    expect(fn () => app(MailingTester::class)->send($admin, $mailing))->toThrow(AuthorizationException::class);
});

it('counts the figures from the journal, the links and the orders and finishes by itself (ML-21)', function (): void {
    $buyer = consenting();
    $leaving = consenting();
    Queue::fake([SendMarketingMessage::class]);
    $admin = mailingAdmin();
    $mailing = startedMailing([], $admin);
    $leaver = MarketingMessage::query()->where('mailing_id', $mailing->id)->where('customer_id', $leaving->id)->firstOrFail();
    sendMailingRows($mailing);

    app(ConsentService::class)->revoke($leaving, MarketingChannel::Email, MarketingConsentSource::UnsubscribeLink, messageId: $leaver->id);
    $link = PromoLink::query()->where('mailing_id', $mailing->id)->firstOrFail();
    $this->get('/go/'.$link->slug, ['User-Agent' => 'Mozilla/5.0']);
    $order = Order::factory()->create(['customer_id' => $buyer->id, 'total' => '1500.50']);
    $order->forceFill(['promo_link_id' => $link->id])->save();
    MarketingMessage::query()->where('customer_id', $buyer->id)->update(['order_id' => $order->id]);

    $this->travel(1)->minutes();
    app(MarketingDispatcher::class)->run();
    $mailing->refresh();
    $figures = app(MailingFigures::class)->for($mailing);

    expect($mailing->status)->toBe(MailingStatus::Sent)
        ->and($mailing->finished_at)->not->toBeNull()
        ->and($mailing->totals['statuses']['sent'])->toBe(2)
        ->and($figures['unsubscribed'])->toBe(1)
        ->and($figures['clicks'])->toBe(1)
        ->and([$figures['orders_link'], $figures['orders_link_sum'], $figures['orders_after'], $figures['orders_after_sum']])->toBe([1, 150050, 1, 150050]);

    $this->actingAs($admin);
    Livewire::test(ViewMailing::class, ['record' => $mailing->id])->assertSee('отправлено 2 из 2')->assertSee(Money::format(150050));
});

it('keeps the figures on the mailing before the log is pruned (ML-11)', function (): void {
    consenting();
    $mailing = startedMailing();
    sendMailingRows($mailing);
    app(MailingMaintenance::class)->complete();

    $this->travel(13)->months();
    app(MarketingRetention::class)->messages(microtime(true) + 5);

    expect(MarketingMessage::query()->count())->toBe(0)
        ->and($mailing->fresh()->totals['final'])->toBeTrue()
        ->and(app(MailingFigures::class)->for($mailing->fresh())['statuses']['sent'])->toBe(1);
});

it('writes the audit entries of a mailing (ML-22)', function (): void {
    consenting();
    $admin = mailingAdmin();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([], $admin);
    app(MailingService::class)->pause($admin, $mailing);
    app(MailingService::class)->resume($admin, $mailing);
    app(MailingService::class)->cancel($admin, $mailing);
    app(MailingService::class)->delete($admin, draftMailing([], $admin));

    expect(AdminAuditEntry::query()->where('action', 'like', 'mailing.%')->orderBy('id')->pluck('action')->map(fn ($a) => $a instanceof AuditAction ? $a->value : $a)->all())
        ->toBe(['mailing.started', 'mailing.paused', 'mailing.resumed', 'mailing.cancelled', 'mailing.deleted']);
});

it('saves and previews a draft through the form (ML-14, ML-15)', function (): void {
    $this->actingAs(mailingAdmin());

    Livewire::test(CreateMailing::class)
        ->fillForm(['name' => 'Кофе', 'code' => 'coffee', 'channels' => ['email'], 'audience' => 'all', 'subject' => 'Кофе', 'body' => 'Ваш {password}', 'promo_mode' => 'none'])
        ->call('create')
        ->assertHasFormErrors(['body'])
        ->fillForm(['body' => 'Привет, {name}'])
        ->mountAction('preview')->assertMountedActionModalSee('Тема: Кофе')->unmountAction()
        ->call('create')->assertHasNoFormErrors();

    $mailing = Mailing::query()->where('code', 'coffee')->firstOrFail();
    Livewire::test(EditMailing::class, ['record' => $mailing->id])
        ->fillForm(['subject' => 'Новая тема'])->call('save')->assertHasNoFormErrors()
        ->fillForm(['subject' => 'Ещё раз'])->call('save')->assertHasNoFormErrors();
    expect($mailing->fresh()->subject)->toBe('Ещё раз');
});

it('saves the mailing settings and checks the hosts (ML-17, ML-18)', function (): void {
    $this->actingAs(mailingAdmin());

    Livewire::test(ManageReengagementSettings::class)
        ->fillForm(['mailing_min_interval_days' => 3, 'allowed_link_hosts' => ['bad host/']])
        ->call('save')->assertHasFormErrors();
    Livewire::test(ManageReengagementSettings::class)
        ->fillForm(['mailing_min_interval_days' => 3, 'allowed_link_hosts' => ['Partner.Example']])
        ->call('save')->assertHasNoFormErrors();

    $settings = app(ReengagementSettings::class)->refresh();
    expect($settings->mailing_min_interval_days)->toBe(3)->and($settings->allowed_link_hosts)->toBe(['partner.example']);
});

it('seeds demo data that switches nothing on and queues nothing, repeatably (NF-125, D-234)', function (): void {
    marketingSettings(['consent_enabled' => false, 'mailings_enabled' => false]);
    $seeder = app(DemoMarketingSeeder::class);
    $seeder->run();
    $seeder->run();
    $settings = app(ReengagementSettings::class)->refresh();

    expect([$settings->consent_enabled, $settings->mailings_enabled, $settings->segments_enabled, $settings->mail_templates_enabled])->toBe([false, false, false, false])
        ->and(Customer::query()->where('email', 'like', 'demo-customer-%@example.test')->count())->toBe(9)
        ->and(Customer::query()->whereNotNull('marketing_email_at')->count())->toBe(3)
        ->and(CustomerStat::query()->count())->toBe(9)
        ->and(CustomerSegment::query()->where('name', 'like', 'demo%')->count())->toBe(6)
        ->and(Mailing::query()->orderBy('code')->pluck('status', 'code')->all())->toBe(['demo-draft' => MailingStatus::Draft, 'demo-sale' => MailingStatus::Sent])
        ->and(MarketingMessage::query()->whereIn('status', ['queued', 'sending'])->count())->toBe(0)
        ->and(MarketingMessage::query()->count())->toBe(3)
        ->and(MailTemplate::query()->count())->toBe(1);
    Mail::assertNothingSent();
    // The demo mailings belong to the administrator when there is one.
    expect(Mailing::query()->whereNotNull('created_by')->count())->toBe(0);

    $seeder->fresh();
    expect(Customer::query()->count())->toBe(0)->and(Mailing::query()->count())->toBe(0)->and(CustomerSegment::query()->count())->toBe(0)
        ->and(MailTemplate::query()->count())->toBe(0)->and(MarketingMessage::query()->count())->toBe(0);

    $admin = mailingAdmin();
    $seeder->run();
    expect(Mailing::query()->pluck('created_by')->unique()->all())->toBe([$admin->id]);
});

it('removes only its own records with --fresh, not real ones with the same prefix (NF-125)', function (): void {
    marketingSettings(['consent_enabled' => false]);
    $seeder = app(DemoMarketingSeeder::class);
    $seeder->run();
    $real = Mailing::query()->where('code', DemoMarketingSeeder::DRAFT_CODE)->sole()->replicate()->fill(['code' => 'demo-day-2027', 'name' => 'День скидок']);
    $real->save();
    $segment = CustomerSegment::query()->where('name', 'like', 'demo · %')->firstOrFail()->replicate()->fill(['name' => 'demo-покупатели']);
    $segment->save();

    $seeder->fresh();

    expect(Mailing::query()->pluck('code')->all())->toBe(['demo-day-2027'])
        ->and(CustomerSegment::query()->pluck('name')->all())->toBe(['demo-покупатели']);
});

it('gives no demo customer and no consent to a shop with real customers (NF-125)', function (): void {
    marketingSettings(['consent_enabled' => false]);
    Customer::factory()->create(['email' => 'real@shop-customer.ru']);
    app(DemoMarketingSeeder::class)->run();

    expect(Customer::query()->count())->toBe(1)->and(MarketingMessage::query()->count())->toBe(0)
        ->and(MailTemplate::query()->count())->toBe(0)->and(Mailing::query()->pluck('code')->all())->toBe(['demo-draft']);
});

it('never lets a hostile body make a picture or a foreign link in the sent letter (ML-15, ML-18, NF-120)', function (): void {
    $body = implode("\n\n", [
        '![p](https://evil.example/p.png)', '<img src="https://evil.example/r.png">', '<a href="https://evil.example/raw">raw</a>',
        '[http](http://evil.example/a) [rel](//evil.example/b) [back](/\\evil.example) [js](javascript:alert(1))',
        '[join]{name}(https://evil.example/j) !{name}[pic](https://evil.example/i.png)', '[mail](mailto:x@evil.example) [ref][r]',
        '[r]: https://evil.example/ref', 'Свой [каталог](/catalog).',
    ]);
    consenting(attributes: ['name' => '']);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing();
    // Past the check at save, as a changed row or an older rule would be.
    $mailing->forceFill(['body' => $body])->save();
    sendMailingRows($mailing);

    Mail::assertSent(MarketingMail::class, function (MarketingMail $mail) use ($mailing): bool {
        $html = $mail->render();
        // Real elements only: the raw HTML of the body is there as inert text.
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $hrefs = array_map(fn (DOMElement $a): string => $a->getAttribute('href'), iterator_to_array($document->getElementsByTagName('a'), false));
        $base = rtrim((string) config('app.url'), '/');
        $foreign = array_filter($hrefs, fn (string $href): bool => $href !== $base && ! str_starts_with($href, $base.'/'));

        return $foreign === [] && $document->getElementsByTagName('img')->length === 0 && in_array($base.'/go/m'.$mailing->id.'-1', $hrefs, true)
            && str_contains($html, '&lt;img');
    });
});

it('refuses at save a link that an empty value would put together, and code blocks (ML-18)', function (string $body): void {
    expect(fn () => draftMailing(['body' => $body]))->toThrow(ValidationException::class);
})->with(['[a]{name}(https://evil.example)', 'Введите `KOD`', "```\nкод\n```"]);

it('gives the second channel no second code when the shared one is used up (ML-19)', function (): void {
    $customer = consenting(telegram: true);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([
        'channels' => ['email', 'telegram'], 'body' => 'Код {promo_code}', 'telegram_body' => 'Код {promo_code}',
        'promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14],
    ]);
    $rows = MarketingMessage::query()->where('mailing_id', $mailing->id)->orderBy('id')->get();
    DB::table('marketing_messages')->where('id', $rows[0]->id)->update(['status' => 'sent']);
    PromoCode::query()->where('customer_id', $customer->id)->update(['usage_count' => 1]);
    staffBot();
    DB::table('marketing_messages')->where('id', $rows[1]->id)->update(['status' => 'sending', 'claimed_at' => now(), 'promo_code_id' => null]);
    app()->call([new SendMarketingMessage($rows[1]->id), 'handle']);

    expect($rows[1]->fresh()->skip_reason)->toBe(MarketingSkipReason::PromoUnavailable)
        ->and(PromoCode::query()->whereNotNull('customer_id')->count())->toBe(1);
});

/** A product on sale with two modifications. */
function productWithSizes(string $axisName): Product
{
    $axis = optionWith($axisName, ['S', 'M']);
    $product = variantCard(['base_price' => '700.00'], $axis);

    foreach ($axis->values as $value) {
        variantOf($product, [$value], ['stock_qty' => 5]);
    }

    return $product->fresh();
}

/** @return int queries of the send job of one queued row */
function sendJobQueries(MarketingMessage $row): int
{
    DB::table('marketing_messages')->where('id', $row->id)->update(['status' => 'sending', 'claimed_at' => now()]);
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();
    app()->call([new SendMarketingMessage($row->id), 'handle']);
    DB::disableQueryLog();
    $count = count(DB::getQueryLog());

    return $count;
}

it('keeps the send job of a mailing with six products within its query budget (NF-118)', function (bool $personal, int $budget): void {
    staffBot();
    fakeTelegramSend();
    marketingSettings(['customer_interval_days' => 0, 'telegram_per_minute' => 600]);
    $products = collect(range(1, 4))->map(fn (): Product => sellable(['stock_qty' => 5]))
        ->concat(collect(range(1, 2))->map(fn (int $i): Product => productWithSizes('Размер '.$i)));
    consenting(telegram: true);
    consenting(telegram: true);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([
        'channels' => ['email', 'telegram'], 'telegram_body' => 'Новинки для {name}', 'body' => 'Привет, {name}! [каталог](/catalog)',
        'product_ids' => $products->pluck('id')->all(), 'button_text' => 'Смотреть', 'button_url' => '/catalog',
    ] + ($personal ? ['promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14]] : []));

    foreach (MarketingMessage::query()->where('mailing_id', $mailing->id)->orderBy('id')->get() as $row) {
        expect(sendJobQueries($row))->toBeLessThanOrEqual($budget, $row->channel->value);
    }

    Mail::assertSent(MarketingMail::class, fn (MarketingMail $mail): bool => count($mail->marketing->products) === 6);
})->with(['without a code' => [false, 15], 'with a personal code' => [true, 16]]);

/** @return int queries of one rendering of an admin page */
function pageQueries(string $page, array $parameters = []): int
{
    Cache::flush();
    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test($page, $parameters)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('counts the figures of the card once, sending and sent, within the page budgets (NF-118)', function (): void {
    marketingSettings(['segments_enabled' => true, 'customer_interval_days' => 0]);
    $admin = mailingAdmin();
    consenting(telegram: true);
    consenting();
    $segment = app(SegmentService::class)->save($admin, null, ['name' => 'Все', 'conditions' => [['type' => 'orders_count', 'from' => 0, 'to' => 0]]]);
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing(['audience' => 'segment', 'segment_id' => $segment->id, 'body' => 'Код {promo_code}',
        'promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14]], $admin);
    $draft = draftMailing([], $admin);
    $this->actingAs($admin);

    expect(pageQueries(ViewMailing::class, ['record' => $mailing->id]))->toBeLessThanOrEqual(10);
    sendMailingRows($mailing);
    app(MailingMaintenance::class)->complete();

    expect($mailing->fresh()->status)->toBe(MailingStatus::Sent)
        ->and(pageQueries(ViewMailing::class, ['record' => $mailing->id]))->toBeLessThanOrEqual(10)
        ->and(pageQueries(ViewMailing::class, ['record' => $draft->id]))->toBeLessThanOrEqual(10)
        ->and(pageQueries(ListMailings::class))->toBeLessThanOrEqual(8)
        ->and(pageQueries(CreateMailing::class))->toBeLessThanOrEqual(8)
        ->and(pageQueries(EditMailing::class, ['record' => $draft->id]))->toBeLessThanOrEqual(8);
});

it('does not count newer content as tested (ML-20)', function (): void {
    $admin = mailingAdmin();
    $mailing = draftMailing([], $admin);
    // A colleague saves while the letter is on its way.
    Mail::shouldReceive('mailer')->andReturnSelf();
    Mail::shouldReceive('to')->andReturnSelf();
    Mail::shouldReceive('send')->andReturnUsing(function () use ($mailing): void {
        DB::table('mailings')->where('id', $mailing->id)->update(['version' => $mailing->version + 1]);
    });

    expect(fn () => app(MailingTester::class)->send($admin, $mailing))->toThrow(MailingException::class)
        ->and($mailing->fresh()->test_sent_at)->toBeNull();
});

it('refuses variables in the button and addresses that lead elsewhere in disguise (ML-15, ML-18)', function (array $data, string $field): void {
    try {
        draftMailing($data);
        $this->fail('Saved.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'variable in the button' => [['button_text' => 'Для {name}', 'button_url' => '/catalog'], 'button_text'],
    'backslash link' => [['body' => '[a](/\\evil.example)'], 'body'],
    'encoded backslash link' => [['body' => '[a](/%5cevil.example)'], 'body'],
    'encoded backslash button' => [['button_text' => 'Да', 'button_url' => '/%5Cevil.example'], 'button_url'],
    'own host with two slashes' => [['body' => '[a](http://localhost//evil.example)'], 'body'],
]);

it('finishes a paused mailing whose rows have all expired (ML-04, ML-21)', function (): void {
    consenting();
    $admin = mailingAdmin();
    Queue::fake([SendMarketingMessage::class]);
    $mailing = startedMailing([], $admin);
    app(MailingService::class)->pause($admin, $mailing);
    app(MarketingDispatcher::class)->run();
    expect($mailing->fresh()->status)->toBe(MailingStatus::Paused);

    $this->travel(8)->days();
    app(MarketingDispatcher::class)->run();

    expect($mailing->fresh()->status)->toBe(MailingStatus::Sent)
        ->and($mailing->fresh()->totals['reasons'])->toBe(['expired' => 1]);
});

it('prepares in chained jobs of bounded steps (ML-16, NF-117)', function (): void {
    // A step that runs out of time at once: one part of the work per job, as with a very large base.
    config(['shop.mailing_step_seconds' => 0]);
    Queue::fake([PrepareMailing::class, SendMarketingMessage::class]);
    marketingSettings(['customer_interval_days' => 0]);
    // Ids spread over several ranges of 1000.
    foreach ([1, 1500, 2600, 3700, 4800] as $id) {
        consenting(attributes: ['id' => $id]);
    }

    $mailing = startedMailing();
    $jobs = 0;

    while ($mailing->fresh()->status === MailingStatus::Preparing && $jobs < 50) {
        $job = Queue::pushed(PrepareMailing::class)->last();
        app()->call([$job, 'handle']);
        $jobs++;
    }

    expect($mailing->fresh()->status)->toBe(MailingStatus::Sending)
        ->and($jobs)->toBeGreaterThanOrEqual(5)
        ->and(Queue::pushed(PrepareMailing::class))->toHaveCount($jobs)
        ->and(MarketingMessage::query()->where('mailing_id', $mailing->id)->count())->toBe(5);
});

it('counts the closed hours and days in the estimate (ML-04, ML-16)', function (): void {
    marketingSettings(['email_per_hour' => 100, 'email_per_day' => 1000, 'send_from' => '10:00', 'send_to' => '20:00', 'send_weekdays' => [1, 2, 3, 4, 5, 6, 7]]);
    $service = app(MailingService::class);
    $at = CarbonImmutable::parse('2026-12-23 19:30:00');

    // Half an hour today, the rest from ten tomorrow.
    expect($service->finishAt(100, $at)->format('Y-m-d H:i'))->toBe('2026-12-24 10:30')
        ->and($service->estimate(100, $at))->toBe(__('mailings.estimate.hours', ['count' => 15]))
        ->and($service->estimate(100, $at->setTime(12, 0)))->toBe(__('mailings.estimate.hours', ['count' => 1]))
        ->and($service->estimate(3000, $at->setTime(10, 0)))->toBe(__('mailings.estimate.days', ['count' => 3]));
});

it('warns when the personal codes expire before the letters leave (ML-19)', function (): void {
    marketingSettings(['email_per_hour' => 1, 'email_per_day' => 1]);
    $service = app(MailingService::class);
    $summary = ['recipients' => 30, 'channels' => ['email' => 30]];
    $params = fn (int $days): array => ['promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => $days]];
    $warning = fn (int $days): string => __('mailings.warnings.personal_codes_expire', ['days' => $days]);

    expect($service->warnings(draftMailing($params(3)), $summary))->toContain($warning(3))
        ->and($service->warnings(draftMailing($params(60)), $summary))->not->toContain($warning(60));
});

it('counts the recipients of a launch once per loaded mailing (ML-16)', function (): void {
    consenting();
    $mailing = draftMailing();
    $recipients = app(MailingRecipients::class);
    $first = $recipients->summaryOnce($mailing);
    DB::enableQueryLog();

    expect($recipients->summaryOnce($mailing))->toBe($first)->and(DB::getQueryLog())->toBe([]);
});

it('issues the codes of a large mailing one batch per job (ML-19, NF-117)', function (): void {
    Queue::fake([PrepareMailing::class]);
    foreach (range(1, 3) as $i) {
        consenting();
    }
    $mailing = startedMailing(['promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14]]);
    $preparer = app(MailingPreparer::class);
    $token = $mailing->prepare_state['token'];

    // The job that issued codes asks for a new one even with time left.
    $delays = [];

    while (($delay = $preparer->step($mailing->id, $token, microtime(true) + 25)) !== null) {
        $delays[] = $delay;
    }

    expect($delays)->toBe([0])->and($mailing->fresh()->status)->toBe(MailingStatus::Sending)
        ->and(PromoCode::query()->whereNotNull('customer_id')->count())->toBe(3);
});

it('ends a job of codes when its time is up (ML-19, NF-117)', function (): void {
    Queue::fake([PrepareMailing::class]);
    config(['shop.mailing_code_seconds' => 0]);
    foreach (range(1, 3) as $i) {
        consenting();
    }
    $mailing = startedMailing(['promo_mode' => 'personal', 'promo_params' => ['type' => 'percent', 'value' => '10', 'days' => 14]]);
    $preparer = app(MailingPreparer::class);
    $token = $mailing->prepare_state['token'];
    $codes = fn (): int => PromoCode::query()->whereNotNull('customer_id')->count();

    // The first job runs up to the codes and issues one of them before it looks at the clock.
    expect($preparer->step($mailing->id, $token, microtime(true) + 25))->toBe(0)->and($codes())->toBe(1)
        ->and($preparer->step($mailing->id, $token, microtime(true) + 25))->toBe(0)->and($codes())->toBe(2);
});
