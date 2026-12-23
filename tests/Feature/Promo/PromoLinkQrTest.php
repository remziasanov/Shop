<?php

declare(strict_types=1);

use App\Enums\PromoQrTarget;
use App\Filament\Resources\PromoLinks\Pages\EditPromoLink;
use App\Filament\Resources\PromoLinks\Pages\ListPromoLinks;
use App\Filament\Resources\PromoLinks\Pages\ViewPromoLink;
use App\Models\PromoLink;
use App\Models\User;
use App\Services\Promo\PromoLinkQr;
use App\Settings\TelegramSettings;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    config(['app.url' => 'https://shop.example.test/']);
});

function qrConnectBot(): void
{
    $settings = app(TelegramSettings::class);
    $settings->bot_username = '@shop_test_bot';
    $settings->save();
}

function qrDecode(string $png): string
{
    return (string) (new QRCode)->readFromBlob($png)->data;
}

function qrDownload(PromoLink $link, string $format = 'png', array $query = []): string
{
    return route('admin.promo-links.qr', ['promoLink' => $link->id, 'format' => $format, ...$query]);
}

it('encodes the absolute /go/{slug} address built from APP_URL, and the startapp link once a bot is connected (PM-29)', function (): void {
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    $qr = app(PromoLinkQr::class);

    expect($qr->url($link))->toBe('https://shop.example.test/go/leaflet')
        ->and($qr->url($link, PromoQrTarget::Telegram))->toBeNull();

    qrConnectBot();

    expect(app(PromoLinkQr::class)->url($link, PromoQrTarget::Telegram))->toBe('https://t.me/shop_test_bot?startapp=go_leaflet');
});

it('renders a PNG of the exact size that reads back to the address (PM-30, PM-32)', function (int $size): void {
    $url = 'https://shop.example.test/go/leaflet';
    $png = app(PromoLinkQr::class)->png($url, $size);

    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and(array_slice((array) getimagesizefromstring($png), 0, 2))->toBe([$size, $size])
        ->and(qrDecode($png))->toBe($url);

    // Black on white with a quiet zone: the corner is white.
    $image = imagecreatefromstring($png);
    expect(imagecolorsforindex($image, imagecolorat($image, 0, 0)))->toMatchArray(['red' => 255, 'green' => 255, 'blue' => 255]);
})->with([512, 1024]);

it('renders the largest PNG size (PM-30)', function (): void {
    $png = app(PromoLinkQr::class)->png('https://shop.example.test/go/'.str_repeat('a', 64), 2048);

    expect(array_slice((array) getimagesizefromstring($png), 0, 2))->toBe([2048, 2048]);
});

it('keeps a quiet zone of four modules and error correction Q (PM-30)', function (): void {
    $url = 'https://shop.example.test/go/leaflet';
    $result = (new QRCode)->readFromBlob(app(PromoLinkQr::class)->png($url, 512));
    preg_match('/viewBox="0 0 (\d+) \1"/', app(PromoLinkQr::class)->svg($url), $m);

    expect((string) $result->eccLevel)->toBe((string) new EccLevel(EccLevel::Q))
        ->and((int) $m[1])->toBe($result->version->getDimension() + 8);
});

it('renders a well-formed SVG without scripts, links or rasters (PM-30, PM-32)', function (): void {
    $svg = app(PromoLinkQr::class)->svg('https://shop.example.test/go/leaflet');

    $document = new DOMDocument;
    expect($document->loadXML($svg))->toBeTrue()
        ->and($document->documentElement?->nodeName)->toBe('svg')
        ->and($svg)->not->toContain('<script')->not->toContain('href')->not->toContain('<image')->not->toContain('url(')
        ->and($svg)->toContain('fill="#000"')->toContain('fill="#fff"');
});

it('keeps the file extension out of the download path (PM-31)', function (string $format): void {
    $link = PromoLink::factory()->create();

    expect((string) parse_url(qrDownload($link, $format), PHP_URL_PATH))->toBe('/admin/promo-links/'.$link->id.'/qr/'.$format);
})->with(['png', 'svg']);

it('downloads PNG and SVG as private attachments named after the slug (PM-31)', function (): void {
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    actingAs(staffWith(['promo_links.view']));

    $png = get(qrDownload($link))->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'attachment; filename="qr-leaflet.png"')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect((string) $png->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and(array_slice((array) getimagesizefromstring((string) $png->getContent()), 0, 2))->toBe([1024, 1024])
        ->and(qrDecode((string) $png->getContent()))->toBe('https://shop.example.test/go/leaflet');

    get(qrDownload($link, 'svg', ['size' => 2048]))->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')
        ->assertHeader('Content-Disposition', 'attachment; filename="qr-leaflet.svg"');
});

it('ignores any address sent in the request (PM-29)', function (): void {
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    actingAs(staffWith(['promo_links.view']));

    $png = get(qrDownload($link, 'png', ['size' => 512, 'url' => 'https://evil.example']))->assertOk();

    expect(qrDecode((string) $png->getContent()))->toBe('https://shop.example.test/go/leaflet');
});

it('serves the Telegram code only while a bot is connected (PM-29, PM-32)', function (): void {
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    actingAs(staffWith(['promo_links.view']));

    get(qrDownload($link, 'png', ['target' => 'telegram']))->assertStatus(422);

    qrConnectBot();
    $png = get(qrDownload($link, 'png', ['target' => 'telegram', 'size' => 512]))->assertOk();

    expect(qrDecode((string) $png->getContent()))->toBe('https://t.me/shop_test_bot?startapp=go_leaflet');
});

it('rejects an unknown size, target, format or link (PM-31)', function (): void {
    $link = PromoLink::factory()->create();
    actingAs(staffWith(['promo_links.view']));

    get(qrDownload($link, 'png', ['size' => 100]))->assertStatus(422);
    get(qrDownload($link, 'png', ['size' => '1024abc']))->assertStatus(422);
    get(qrDownload($link, 'png', ['size' => ['1024']]))->assertStatus(422);
    get(qrDownload($link, 'svg', ['target' => 'vk']))->assertStatus(422);
    get('/admin/promo-links/'.$link->id.'/qr/gif')->assertNotFound();
    get('/admin/promo-links/999999/qr/png')->assertNotFound();
    get('/admin/promo-links/'.$link->id.'/qr.png')->assertNotFound();
});

it('forbids staff without promo_links.view and sends a guest to the login page (PM-31)', function (): void {
    $link = PromoLink::factory()->create();

    get(qrDownload($link))->assertRedirect('/admin/login');

    actingAs(staffWith(['dashboard.view']));
    get(qrDownload($link))->assertForbidden();

    actingAs(User::factory()->manager()->create());
    get(qrDownload($link))->assertOk();
});

it('allows 60 downloads a minute per staff member (PM-31)', function (): void {
    $link = PromoLink::factory()->create();
    actingAs(staffWith(['promo_links.view']));

    for ($i = 0; $i < 60; $i++) {
        get(qrDownload($link, 'svg'))->assertOk();
    }

    get(qrDownload($link, 'svg'))->assertStatus(429);
});

it('offers «QR-код» on the list, view and edit pages with a preview and downloads (PM-28)', function (): void {
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    actingAs(User::factory()->admin()->create());

    Livewire::test(ListPromoLinks::class)
        ->assertActionVisible(TestAction::make('qr')->table($link))
        ->mountAction(TestAction::make('qr')->table($link))
        ->assertMountedActionModalSee(['https://shop.example.test/go/leaflet', 'Скачать PNG', 'Скачать SVG'])
        ->assertMountedActionModalSeeHtml(['data:image/svg+xml;base64,', qrDownload($link, 'svg', ['target' => 'site'])])
        ->assertMountedActionModalDontSee(['Telegram', 'ссылка сейчас не работает']);

    foreach ([ViewPromoLink::class, EditPromoLink::class] as $page) {
        Livewire::test($page, ['record' => $link->id])
            ->assertActionVisible('qr')
            ->mountAction('qr')
            ->assertMountedActionModalSee(['https://shop.example.test/go/leaflet', 'Скачать SVG']);
    }
});

it('shows the Telegram switch when a bot is connected (PM-29)', function (): void {
    qrConnectBot();
    $link = PromoLink::factory()->create(['slug' => 'leaflet']);
    actingAs(User::factory()->admin()->create());

    Livewire::test(ViewPromoLink::class, ['record' => $link->id])
        ->mountAction('qr')
        ->assertMountedActionModalSee(['Сайт', 'Telegram', 'https://t.me/shop_test_bot?startapp=go_leaflet']);
});

it('warns in the window about a switched off, not started or expired link (PM-29, PM-32)', function (array $state, string $reason): void {
    $link = PromoLink::factory()->create($state);
    actingAs(User::factory()->admin()->create());

    Livewire::test(ViewPromoLink::class, ['record' => $link->id])
        ->mountAction('qr')
        ->assertMountedActionModalSee([__('promo_qr.warning', ['reason' => __('promo.link.reasons.'.$reason)]), 'Скачать PNG']);
})->with([
    'inactive' => [['is_active' => false], 'inactive'],
    'not started' => [fn (): array => ['starts_at' => now()->addDay()], 'not_started'],
    'expired' => [fn (): array => ['ends_at' => now()->subDay()], 'expired'],
]);
