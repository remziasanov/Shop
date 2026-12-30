<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\MailTemplateKey;
use App\Enums\OrderStatus;
use App\Enums\VerificationPurpose;
use App\Filament\Pages\EditMailTemplate;
use App\Filament\Pages\MailTemplates;
use App\Mail\BackInStockMail;
use App\Mail\CertificateExpiringMail;
use App\Mail\CustomerCodeMail;
use App\Mail\CustomerExportReadyMail;
use App\Mail\GiftCertificateMail;
use App\Mail\MarketingMail;
use App\Mail\OrderItemsChangedCustomerMail;
use App\Mail\OrderPaymentCustomerMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderReturnCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Mail\OrderTrackingCustomerMail;
use App\Mail\ReviewRequestMail;
use App\Mail\WholesaleDecisionMail;
use App\Models\AdminAuditEntry;
use App\Models\GiftCertificate;
use App\Models\MailTemplate;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\User;
use App\Services\Marketing\AdTexts;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingSample;
use App\Services\Notifications\Templates\MailTemplateCatalog;
use App\Services\Notifications\Templates\MailTemplateDemo;
use App\Services\Notifications\Templates\MailTemplateSaver;
use App\Services\Notifications\Templates\MailTemplateStore;
use App\Services\Notifications\Templates\MailTemplateTester;
use App\Services\Notifications\Templates\TemplateText;
use App\Settings\OrderDeskSettings;
use App\Support\MarkdownEscaper;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * ET-01…ET-11: the editor of service mails.
 */

beforeEach(function (): void {
    view()->addNamespace('standard-mail', base_path('tests/fixtures/mail-standard'));
});

function editorOn(bool $on = true): void
{
    marketingSettings(['mail_templates_enabled' => $on, 'mailings_enabled' => false, 'consent_enabled' => false]);
}

/** Every service letter of the catalogue with real models, keyed by the template key. */
function serviceMails(): array
{
    $desk = app(OrderDeskSettings::class);
    $desk->tracking_enabled = true;
    $desk->save();

    $order = Order::factory()->withItems(2)->create([
        'customer_name' => 'Ирина Тест', 'customer_email' => 'buyer@example.test', 'delivery_method' => 'Самовывоз',
    ]);
    $order->forceFill(['tracking_number' => 'RU123', 'shipping_carrier_name' => 'Почта'])->save();
    $order = $order->fresh();
    $reservation = Order::factory()->reservation()->withItems()->create(['customer_email' => 'buyer@example.test']);
    $inquiry = Order::factory()->inquiry()->create(['customer_email' => 'buyer@example.test']);
    $return = OrderReturn::factory()->create(['order_id' => $order->id]);
    OrderReturnItem::factory()->create(['return_id' => $return->id, 'order_item_id' => $order->items->first()->id]);
    $return = $return->fresh()->load('items.orderItem');

    $mails = [
        'order_placed' => new OrderPlacedCustomerMail($order),
        'reservation_placed' => new OrderPlacedCustomerMail($reservation),
        'inquiry_placed' => new OrderPlacedCustomerMail($inquiry),
        'items_changed' => new OrderItemsChangedCustomerMail($order, 1000, 2000),
        'payment_received' => new OrderPaymentCustomerMail($order, false, 500, 500, 1000),
        'payment_refunded' => new OrderPaymentCustomerMail($order, true, 500, 0, 1000),
        'tracking' => new OrderTrackingCustomerMail($order),
        'order_return' => new OrderReturnCustomerMail($order, $return, 'Вернём на карту.'),
        'back_in_stock' => new BackInStockMail('Кофе', 'Молотый', 'https://shop.example.test/p', '500 ₽'),
        'review_request' => new ReviewRequestMail($order, [['name' => 'Кофе', 'url' => 'https://shop.example.test/p', 'image' => null]]),
        'wholesale_approved' => new WholesaleDecisionMail('Ирина', true, 'Опт', ['Оптовые цены'], null, 'https://shop.example.test/a'),
        'wholesale_rejected' => new WholesaleDecisionMail('Ирина', false, null, [], 'Нет ИНН', 'https://shop.example.test/a'),
        'export_ready' => new CustomerExportReadyMail('Ирина', 'XLSX', 'https://shop.example.test/e', '01.01.2027'),
        'gift_certificate' => new GiftCertificateMail(GiftCertificate::factory()->create(['recipient_name' => 'Ирина']), 'ABCD-EFGH-JKMN-PQRS'),
        'certificate_expiring' => new CertificateExpiringMail(GiftCertificate::factory()->create()),
    ];

    foreach (MailTemplateKey::cases() as $key) {
        if ($key->isStatus()) {
            $mails[$key->value] = new OrderStatusChangedCustomerMail($order, OrderStatus::from(substr($key->value, 7)));
        }
    }

    return $mails;
}

/** @return array{subject: string, html: string, text: string} */
function sentParts(Mailable $mail): array
{
    Mail::to('buyer@example.test')->sendNow($mail);
    $message = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return ['subject' => $message->getSubject(), 'html' => $message->getHtmlBody(), 'text' => $message->getTextBody()];
}

function customEverything(): void
{
    foreach (MailTemplateKey::cases() as $key) {
        MailTemplate::query()->updateOrCreate(['key' => $key->value], [
            'subject' => 'Моя тема {shop_name}', 'intro' => 'Моё вступление **{shop_name}**', 'outro' => 'Моё заключение',
        ]);
    }

    app(MailTemplateStore::class)->forget();
}

it('sends byte-identical mails while the editor is off, saved texts or not (ET-01, ET-11)', function (): void {
    $this->travelTo(now()->startOfSecond());
    $mails = serviceMails();

    editorOn(false);
    $before = array_map(fn (Mailable $mail): array => sentParts(clone $mail), $mails);
    customEverything();

    foreach ($mails as $name => $mail) {
        $parts = sentParts($mail);
        expect($parts)->toBe($before[$name], $name);

        // The same letter from the views as they were before the editor.
        $view = $mail->content()->markdown;
        $data = $mail->buildViewData();
        $standard = 'standard-mail::'.substr($view, 5);
        expect($parts['html'])->toBe((string) app(Markdown::class)->render($standard, $data), $name)
            ->and($parts['text'])->toBe(MarkdownEscaper::unescape((string) app(Markdown::class)->renderText($standard, $data)), $name);
    }
});

it('keeps the standard mails when the editor is on but a letter has no own texts (ET-03)', function (): void {
    $this->travelTo(now()->startOfSecond());
    $mails = serviceMails();
    editorOn(false);
    $before = array_map(fn (Mailable $mail): array => sentParts(clone $mail), $mails);
    editorOn();
    MailTemplate::query()->create(['key' => 'order_placed', 'subject' => ' ', 'intro' => '', 'outro' => null]);

    foreach ($mails as $name => $mail) {
        expect(sentParts($mail))->toBe($before[$name], $name);
    }
});

it('applies the own texts to every letter and keeps the system blocks (ET-02, ET-03)', function (): void {
    $mails = serviceMails();
    editorOn();
    customEverything();

    foreach ($mails as $name => $mail) {
        $parts = sentParts($mail);
        expect($parts['subject'])->toStartWith('Моя тема')
            ->and($parts['html'])->toContain('Моё вступление')->toContain('Моё заключение')->toContain('<strong')
            ->and($parts['text'])->toContain('Моё вступление')->not->toContain('<strong')->not->toContain('**Моя');
    }

    $placed = sentParts(serviceMails()['order_placed']);
    expect($placed['text'])->toContain('Товар')->toContain('Итого');
    expect(sentParts(serviceMails()['payment_received'])['text'])->toContain(__('payments.not_receipt'));
});

it('builds the demonstration letter of every key without reading real requests (ET-07, ET-11)', function (): void {
    editorOn();
    DB::enableQueryLog();

    foreach (MailTemplateKey::cases() as $key) {
        foreach ([[], ['intro' => 'Свой текст {shop_name}', 'subject' => 'Своя тема']] as $draft) {
            $html = app(MailTemplateDemo::class)->mailable($key, $draft)->render();
            expect($html)->not->toBeEmpty();

            if ($draft !== []) {
                expect($html)->toContain('Свой текст');
            }
        }
    }

    $orderQueries = array_filter(DB::getQueryLog(), fn (array $q): bool => preg_match('/from [`"]?orders\b/i', $q['query']) === 1);
    expect($orderQueries)->toBe([]);
});

it('knows every mail class of the project (ET-02)', function (): void {
    $catalog = app(MailTemplateCatalog::class);
    $known = array_merge(MailTemplateCatalog::EXCLUDED, array_map($catalog->mailClass(...), MailTemplateKey::cases()));

    foreach (glob(app_path('Mail/*.php')) as $file) {
        expect($known)->toContain('App\\Mail\\'.basename($file, '.php'));
    }

    // Code and security mails have no key.
    expect(array_map($catalog->mailClass(...), MailTemplateKey::cases()))->not->toContain(CustomerCodeMail::class);
});

it('escapes values, never expands them again and runs no code (ET-05, NF-120)', function (): void {
    editorOn();
    $admin = User::factory()->admin()->create();
    app(MailTemplateSaver::class)->save($admin, MailTemplateKey::OrderPlaced, [
        'subject' => 'Заказ {customer_name}',
        'intro' => 'Привет, {customer_name}! {{ 1+1 }} @php echo 7; @endphp <?php echo 8; ?> <script>alert(1)</script>',
    ]);
    $order = Order::factory()->withItems()->create(['customer_name' => "[x](javascript:alert(1)) {total} <script>y</script> # **b**\r\nBcc: a@example.test"]);

    $parts = sentParts(new OrderPlacedCustomerMail($order));

    expect($parts['html'])->not->toContain('<script')->not->toContain('href="javascript')->toContain('{total}')
        ->toContain('{{ 1+1 }}')->toContain('@php')->toContain('&lt;?php')->not->toContain('<h1>b')
        ->and($parts['subject'])->not->toContain("\n")->not->toContain("\r")
        ->and($parts['text'])->toContain('**b**');
});

it('refuses unknown variables, pictures, headings and foreign schemes (ET-05, ET-06)', function (string $text): void {
    editorOn();

    expect(fn () => app(MailTemplateSaver::class)->save(User::factory()->admin()->create(), MailTemplateKey::OrderPlaced, ['intro' => $text]))
        ->toThrow(ValidationException::class);
    expect(MailTemplate::query()->count())->toBe(0);
})->with([
    'unknown variable' => '{status}',
    'variable in a link' => '[a](https://example.test/{order_number})',
    'picture' => '![a](https://example.test/x.png)',
    'heading' => '# Заголовок',
    'http' => '[a](http://example.test)',
    'javascript' => '[a](javascript:alert(1))',
    'protocol relative' => '[a](//evil.example)',
    'picture through an empty value' => '!{customer_name}[a](https://example.test/x.png)',
    'link through an empty value' => '[a]{customer_name}(http://example.test/)',
]);

it('falls back to the standard text when a template breaks and marks it (ET-08)', function (): void {
    editorOn();
    // A damaged entry that only the cache can hold: MySQL refuses the bytes in the table.
    MailTemplate::query()->create(['key' => 'order_placed', 'intro' => 'Целый текст', 'subject' => 'Тема']);
    Cache::forever(MailTemplateStore::CACHE_KEY, ['order_placed' => [
        'subject' => 'Тема', 'intro' => "\xC3\x28 broken", 'outro' => null, 'telegram_body' => null, 'fallback' => false,
    ]]);
    $order = Order::factory()->withItems()->create();

    $parts = sentParts(new OrderPlacedCustomerMail($order));

    expect($parts['html'])->toContain(__('notifications.mail.default_thanks.order'))
        ->and($parts['subject'])->toContain($order->number)
        ->and(MailTemplate::query()->sole()->fallback_at)->not->toBeNull();

    MailTemplate::query()->update(['intro' => 'Исправлено']);
    app(MailTemplateStore::class)->forget();
    sentParts(new OrderPlacedCustomerMail($order));
    expect(MailTemplate::query()->sole()->fallback_at)->toBeNull();
});

it('reads the texts once from the cache and drops it on save (ET-04)', function (): void {
    editorOn();
    $admin = User::factory()->admin()->create();
    app(MailTemplateSaver::class)->save($admin, MailTemplateKey::Tracking, ['subject' => 'Первая']);
    $mail = serviceMails()['tracking'];
    expect(sentParts(clone $mail)['subject'])->toBe('Первая');

    DB::enableQueryLog();
    sentParts(clone $mail);
    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'mail_templates')))->toBe([]);

    app(MailTemplateSaver::class)->save($admin, MailTemplateKey::Tracking, ['subject' => 'Вторая']);
    expect(sentParts(clone $mail)['subject'])->toBe('Вторая');
});

it('keeps one step of undo, resets to the standard text and journals the fields only (ET-07, ET-10)', function (): void {
    editorOn();
    $admin = User::factory()->admin()->create();
    $saver = app(MailTemplateSaver::class);
    $saver->save($admin, MailTemplateKey::Tracking, ['subject' => 'Первая']);
    $saver->save($admin, MailTemplateKey::Tracking, ['subject' => 'Вторая секретная']);

    expect($saver->revert($admin, MailTemplateKey::Tracking)->subject)->toBe('Первая');
    expect($saver->reset($admin, MailTemplateKey::Tracking)->subject)->toBeNull();
    expect($saver->revert($admin, MailTemplateKey::Tracking)->subject)->toBe('Первая');

    $entries = AdminAuditEntry::query()->where('action', AuditAction::MailTemplateReset->value)->get();
    expect($entries)->toHaveCount(1)
        ->and(json_encode(AdminAuditEntry::query()->pluck('data')->all()))->not->toContain('секретная');
});

it('keeps the pages and the service behind their rights and the switch (ET-01, NF-116)', function (): void {
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create();
    editorOn(false);

    $this->actingAs($admin)->get(MailTemplates::getUrl())->assertNotFound();
    Livewire::actingAs($admin)->test(EditMailTemplate::class, ['key' => 'tracking'])->assertNotFound();
    expect(fn () => app(MailTemplateSaver::class)->save($admin, MailTemplateKey::Tracking, ['subject' => 'x']))->toThrow(AuthorizationException::class);
    // Advertising texts do not depend on the editor switch.
    expect(app(MailTemplateSaver::class)->may($admin, MailTemplateKey::ChainWelcome, 'update'))->toBeTrue();

    editorOn();
    expect(MailTemplates::canAccess())->toBeTrue();
    $this->actingAs($admin)->get(MailTemplates::getUrl())->assertOk()->assertSee(__('mail_templates.keys.tracking'));
    $this->actingAs($admin)->get(EditMailTemplate::getUrl(['key' => 'tracking']))->assertOk()->assertSee(__('mail_templates.hints.no_advertising'));
    $this->actingAs($manager)->get(MailTemplates::getUrl())->assertForbidden();
    $this->actingAs($manager)->get(EditMailTemplate::getUrl(['key' => 'tracking']))->assertForbidden();
    $this->actingAs($manager)->get(EditMailTemplate::getUrl(['key' => 'abandoned_cart']))->assertForbidden();
    expect(fn () => app(MailTemplateSaver::class)->save($manager, MailTemplateKey::Tracking, ['subject' => 'x']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(MailTemplateTester::class)->send($manager, MailTemplateKey::Tracking, []))->toThrow(AuthorizationException::class);
});

it('saves, previews and sends a test from the editor page (ET-07)', function (): void {
    editorOn();
    $admin = User::factory()->admin()->create();
    Mail::fake();

    Livewire::actingAs($admin)->test(EditMailTemplate::class, ['key' => 'wholesale_approved'])
        ->fillForm(['intro' => '{status}'])->call('save')->assertHasFormErrors(['intro'])
        ->fillForm(['intro' => 'Привет, {customer_name}', 'subject' => 'Тема'])->call('save')->assertHasNoFormErrors()
        ->mountAction('preview')->assertMountedActionModalSee('Тема');

    Livewire::actingAs($admin)->test(EditMailTemplate::class, ['key' => 'wholesale_approved'])
        ->assertFormSet(['subject' => 'Тема'])->callAction('sendToMe');

    Mail::assertSent(WholesaleDecisionMail::class, fn (WholesaleDecisionMail $mail): bool => $mail->hasTo($admin->email));
});

it('limits test letters to ten an hour (ET-07)', function (): void {
    editorOn();
    Mail::fake();
    $admin = User::factory()->admin()->create();

    foreach (range(1, 10) as $ignored) {
        app(MailTemplateTester::class)->send($admin, MailTemplateKey::Tracking, []);
    }

    expect(fn () => app(MailTemplateTester::class)->send($admin, MailTemplateKey::Tracking, []))->toThrow(AuthorizationException::class);
});

it('does not touch the table for code mails (ET-11)', function (): void {
    editorOn();
    customEverything();
    DB::enableQueryLog();

    $mail = new CustomerCodeMail(VerificationPurpose::cases()[0], '123456', 15, 'Ирина');
    sentParts($mail);

    expect(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'mail_templates')))->toBe([]);
});

it('renders advertising Markdown by the restricted path, whatever it holds (ET-06, NF-120)', function (): void {
    $content = new MarketingContent(
        subject: 'S',
        body: '![a](https://example.test/x.png) [b](http://example.test/) [c](javascript:alert(1)) <b>raw</b> **bold**',
        telegramHtml: 'x',
        outro: '![d](https://example.test/y.png) [e](https://example.test/ok)',
    );

    $html = (new MarketingMail($content, 'https://shop.example.test/u'))->render();

    expect($html)->not->toContain('example.test/x.png')->not->toContain('example.test/y.png')->not->toContain('href="http://example.test')
        ->not->toContain('javascript:')->not->toContain('<b>raw')->toContain('<strong')->toContain('https://example.test/ok');
});

it('keeps the order number in the review request whatever the introduction says (ET-03)', function (): void {
    editorOn();
    MailTemplate::query()->create(['key' => 'review_request', 'intro' => 'Привет']);
    $order = Order::factory()->withItems()->create();

    $parts = sentParts(new ReviewRequestMail($order, [['name' => 'Кофе', 'url' => 'https://shop.example.test/p', 'image' => null]]));

    expect($parts['html'])->toContain($order->number)->toContain('Привет')->not->toContain(__('reviews.request.intro'))
        ->and($parts['text'])->toContain($order->number);
});

it('sends «Отправить себе» of an advertising text as the sample: its mail box and its limit (AC-12)', function (): void {
    marketingSettings();
    Mail::fake();
    $admin = User::factory()->admin()->create();

    foreach (range(1, 5) as $ignored) {
        app(MailTemplateTester::class)->send($admin, MailTemplateKey::AbandonedCart, ['subject' => 'Проба']);
    }

    expect(fn () => app(MailTemplateTester::class)->send($admin, MailTemplateKey::AbandonedCart, []))->toThrow(AuthorizationException::class)
        ->and(fn () => app(MarketingSample::class)->send($admin, MailTemplateKey::AbandonedCart))->toThrow(AuthorizationException::class);
    Mail::assertSent(MarketingMail::class, 5);
});

it('reports code at save and drops an address of another host at output (ET-05, NF-120)', function (): void {
    $text = app(TemplateText::class);

    foreach (['`x`', "```\nx\n```", '    x'] as $source) {
        expect(array_column($text->problems($source, []), 0))->toContain('code_block');
    }

    $html = $text->render('[a](//evil.example/) [b](/\\evil.example) [c](<//evil.example>) [d](/catalog)');

    expect($html)->not->toContain('href="//')->not->toContain('evil.example')->toContain('/catalog" rel="noopener noreferrer">d</a>');
});

it('keeps the variables of a line that starts with a typed tag escaped once (ET-05, NF-120)', function (): void {
    $text = app(TemplateText::class);
    $html = $text->html("<p>{name}</p>\n> <div>{name}\n\n<https://example.com>", ['name' => 'Анна <Ли> *a*'], ['name']);

    expect(substr_count($html, 'Анна &lt;Ли&gt; *a*'))->toBe(2)
        ->and($html)->toContain('&lt;p&gt;', '&lt;div&gt;', 'href="https://example.com"')
        ->not->toContain('&amp;lt;', '\\', '<div>');
});

it('leaves out the line with a promo variable while the message has no code and warns on save (AC-07, TC-08)', function (): void {
    $admin = User::factory()->admin()->create();
    Livewire::actingAs($admin)->test(EditMailTemplate::class, ['key' => 'abandoned_cart'])
        ->fillForm(['intro' => "Корзина ждёт.\nВаш код {promo_code} до {promo_until}.", 'telegram_body' => 'Код {promo_code}'])
        ->call('save')->assertHasNoFormErrors()->assertNotified(__('mail_templates.promo_variable_warning'));
    $texts = app(AdTexts::class);

    $without = $texts->render(MailTemplateKey::AbandonedCart, ['customer_name' => 'Анна']);
    $with = $texts->render(MailTemplateKey::AbandonedCart, ['customer_name' => 'Анна', 'promo_code' => 'CART-AB12', 'promo_discount' => '10%', 'promo_until' => '01.02.2027']);

    expect($without['intro'])->toContain('Корзина ждёт')->not->toContain('Ваш код')
        ->and($without['telegram'])->not->toBe('')->not->toContain('Код')
        ->and($with['intro'])->toContain('CART\-AB12')
        ->and($with['telegram'])->toContain('CART-AB12');
});
