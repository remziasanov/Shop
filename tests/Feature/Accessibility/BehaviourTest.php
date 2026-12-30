<?php

declare(strict_types=1);

use App\Enums\AgeGateMode;
use App\Enums\AgeRestriction;
use App\Models\Page;
use App\Models\TelegramAccount;
use App\Services\Content\DefaultPageTemplates;
use App\Support\ContentLinks;
use Illuminate\Support\Facades\Blade;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

/*
 * AX-01, AX-05…AX-19: what the keyboard and screen readers get, read from the markup and its Alpine attributes. The
 * behaviour in a browser is in the manual checklist (docs/PROGRESS.md).
 */

/** The first element of an XPath query in a page, as its attributes. */
function a11yFirst(string $html, string $query): ?DOMElement
{
    return A11yDom::elements(new DOMXPath(A11yDom::load($html)), $query)[0] ?? null;
}

beforeEach(function (): void {
    $this->shop = a11yShop();
});

it('gives both layouts a skip link first, landmarks with different names and a current breadcrumb (AX-01, AX-05)', function (): void {
    $site = (string) $this->get('/product/futbolka')->assertOk()->getContent();
    $tg = (string) $this->withSession(tgSession(TelegramAccount::factory()->create()))->get('/product/futbolka')->getContent();

    foreach ([$site, $tg] as $html) {
        expect(a11yFirst($html, '//body//a[@href]')?->getAttribute('href'))->toBe('#content')
            ->and(a11yFirst($html, '//nav//*[@aria-current="page"]'))->not->toBeNull()
            ->and(a11yFirst($html, '//main[@id="content"]'))->not->toBeNull();
    }
});

it('operates the header menus, the windows and the gallery with the keyboard (AX-06, AX-10)', function (): void {
    $html = (string) $this->get('/product/futbolka')->getContent();

    expect($html)
        ->toContain('x-data="flyoutMenu"')->toContain('aria-haspopup="true"')
        ->toContain('x-trap.noscroll.inert="open"')->toContain('@keydown.escape.window="open = false"')
        ->toContain("querySelector('[aria-controls=mobile-menu]')?.focus()")
        // A window opens on its heading.
        ->toMatch('/<h2 id="reservation-\d+-title" tabindex="-1" autofocus/');

    signInCustomer($this, $this->shop['customer']);
    $this->get('/account')->assertOk()->assertSee('x-data="dropdownMenu"', false)->assertSee('@keydown="onKey($event)"', false);
});

it('keeps the focus after a removed line of the cart (AX-06)', function (): void {
    $this->withCookie('cart', $this->shop['cart']->token)->get('/cart')
        ->assertOk()->assertSee('data-focus-after="[data-cart-remove]"', false);

    expect(file_get_contents(resource_path('js/a11y.js')))->toContain('data-focus-after')->toContain('data-focus-fallback');
});

it('marks required fields with words, links errors and names the groups (AX-08)', function (): void {
    $html = (string) $this->withCookie('cart', $this->shop['cart']->token)->get('/checkout')->assertOk()->getContent();

    expect($html)->toContain('<span class="sr-only">'.__('a11y.required').'</span>')
        ->toContain('autocomplete="name"')->toContain('autocomplete="tel"')->toContain('autocomplete="email"')
        ->toContain('<fieldset')->toContain('aria-required="true"')
        // The collapsed comment block and its field no longer share an id.
        ->toContain('id="co-note-comment"')->toContain('id="co-comment"');
});

it('keeps one polite and one urgent live region and marks the figures to announce (AX-09)', function (): void {
    foreach (['/', '/cart', '/checkout'] as $url) {
        $html = (string) $this->withCookie('cart', $this->shop['cart']->token)->get($url)->assertOk()->getContent();

        expect(substr_count($html, 'data-announce-polite'))->toBe(1)->and(substr_count($html, 'data-announce-urgent'))->toBe(1);
    }

    expect($html)->toContain('data-announce-change="'.__('a11y.announce.total').'"')
        ->toContain('data-announce-change="'.__('a11y.announce.cart_count').'"')
        ->toContain('data-announce-change="'.__('a11y.announce.delivery').'"')
        ->and(file_get_contents(resource_path('js/wishlist.js')))->toContain('shopAnnounce');
});

it('marks nothing busy by itself on a Livewire request: Livewire marks the sender (AX-09, NF-163)', function (): void {
    $script = (string) file_get_contents(resource_path('js/a11y.js'));

    expect($script)->toContain("hook('commit'")->not->toContain("setAttribute('aria-busy'")
        ->toContain('button.focus({ preventScroll: true })');
});

it('announces inside an open window, whose region is in the window (AX-09, AX-10)', function (): void {
    $modal = Blade::render('<x-storefront.modal id="m" title="T">x</x-storefront.modal>');
    $sheet = Blade::render('<x-storefront.sheet id="s" title="T">x</x-storefront.sheet>');

    foreach ([$modal, $sheet] as $html) {
        expect(a11yFirst($html, '//*[@role="dialog"]//*[@data-dialog-live and @aria-live="polite"]'))->not->toBeNull();
    }

    $script = (string) file_get_contents(resource_path('js/a11y.js'));

    expect($script)->toContain('[role="dialog"][aria-modal="true"]')->toContain("querySelector('[data-dialog-live]')")
        // What a live region already reads is not announced a second time.
        ->toContain('element.closest(\'[role="alert"], [role="status"], [aria-live]\')');
});

it('clears an announcement after a few seconds and when its window closes (AX-09)', function (): void {
    expect((string) file_get_contents(resource_path('js/a11y.js')))
        ->toContain('setTimeout(() => clearRegion(region), 60 + ANNOUNCEMENT_LIFETIME)')
        ->toContain('new IntersectionObserver')->toContain('dialog.getClientRects().length === 0');
});

it('reads the inline styles of the storefront templates into the view check (AX-02)', function (): void {
    $styled = A11yDom::styledAttributes();

    expect($styled)->toHaveKey('data-accordion')->and($styled['role'])->toContain('group', 'tabpanel');
});

it('keeps the announcements of the age question inside its card, not under the phone rule of the overlay', function (): void {
    ageGate(['mode' => AgeGateMode::Site, 'site_min_age' => 18]);
    ageProduct(ageCategory(AgeRestriction::Age18));
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect(a11yFirst($html, '//div[contains(@class, "age-gate")]/div[@data-dialog-live]'))->toBeNull()
        ->and(a11yFirst($html, '//div[contains(@class, "age-gate")]/div//div[@data-dialog-live]'))->not->toBeNull();
});

it('announces discounts, the number of results and the chosen variant (AX-09)', function (): void {
    $this->get('/catalog/odezhda?price_from=100')->assertOk()->assertSee('data-announce-load="'.__('a11y.announce.filters').'"', false);
    $this->get('/product/futbolka')->assertOk()->assertSee('data-variant="'.__('a11y.announce.variant').'"', false);

    foreach (['cart-page', 'checkout-form'] as $view) {
        expect(file_get_contents(resource_path('views/livewire/storefront/'.$view.'.blade.php')))->toContain("__('a11y.announce.discount')");
    }
});

it('returns the focus to the field after a removed promo code or certificate (AX-06)', function (): void {
    foreach (['promo-box' => 'data-promo-input data-focus-fallback', 'certificate-box' => 'data-focus-fallback>'] as $view => $mark) {
        expect(file_get_contents(resource_path('views/livewire/storefront/partials/'.$view.'.blade.php')))->toContain($mark);
    }

    expect(file_get_contents(resource_path('js/a11y.js')))->toContain("closest('[data-promo-box], [data-certificate-box]')");
});

it('makes the cookie banner a region at the end of the page with a skip link to it (AX-10)', function (): void {
    $html = (string) $this->get('/')->getContent();
    $banner = a11yFirst($html, '//*[@id="cookie-banner"]');

    expect($banner?->getAttribute('role'))->toBe('region')->and($banner?->getAttribute('aria-label'))->not->toBe('')
        ->and(a11yFirst($html, '//a[@data-cookie-skip]')?->getAttribute('href'))->toBe('#cookie-banner')
        ->and($html)->not->toContain('data-cookie-banner role="dialog"');

    $this->withUnencryptedCookie('cookie_consent', '1')->get('/')->assertDontSee('data-cookie-skip', false);
});

it('offers the values of a variant as named radio groups that say what is unavailable (AX-11)', function (): void {
    $this->get('/product/futbolka')->assertOk()
        ->assertSee('role="radiogroup" :aria-label="axis.name" @keydown="onRadioKey($event, axis)"', false)
        ->assertSee('role="radio"', false)->assertSee(':aria-checked="(selection[axis.id] === value.id).toString()"', false)
        ->assertSee("shaded(axis.id, value.id) ? ' — ' + labels.unavailable", false);

    expect(file_get_contents(resource_path('js/app.js')))->toContain('onRadioKey')->toContain('this.announce()');
});

it('names prices and extra photos, and links a product once (AX-12)', function (): void {
    $product = (string) $this->get('/product/kruzhka')->assertOk()->getContent();

    expect($product)->toContain(__('a11y.price.old').':')->toContain(__('a11y.price.current').':')
        ->toContain('alt="'.__('a11y.photo_of', ['name' => 'Кружка', 'n' => 2, 'total' => 3]).'"')
        ->and((string) $this->get('/catalog')->getContent())->toContain('tabindex="-1" aria-hidden="true" data-tile');
});

it('continues «Подробнее» on a slide with its title (AX-12)', function (): void {
    $this->get('/')->assertOk()->assertSee('Подробнее<span class="sr-only">: Распродажа</span>', false)
        ->assertSee('Подробнее<span class="sr-only">: Второй слайд</span>', false);
});

it('groups the slides with their number and hides what is off screen (AX-13)', function (): void {
    $this->get('/')->assertOk()->assertSee('aria-roledescription="slide"', false)
        ->assertSee('aria-label="'.__('home.storefront.slide_of', ['n' => 2, 'total' => 2]).'"', false);

    expect(file_get_contents(resource_path('js/app.js')))->toContain("toggleAttribute('inert'")
        ->toContain('prefers-reduced-motion: reduce');
});

it('tells about links that open a new tab, in templates and in formatted text (AX-15)', function (): void {
    $html = ContentLinks::mark('<p><a href="https://example.com" target="_blank">Сайт</a> <a href="/page/x">Наш</a></p>');

    expect($html)->toContain('rel="noopener"')->toContain('>Сайт<span class="sr-only">'.__('a11y.new_tab').'</span></a>')
        ->toContain('<a href="/page/x">Наш</a>')
        ->and(ContentLinks::mark('<a href="/a" rel="nofollow" target="_blank">A</a>'))->toContain('rel="noopener nofollow"')
        ->and(ContentLinks::mark('<p>без ссылок</p>'))->toBe('<p>без ссылок</p>');

    $this->get('/page/'.$this->shop['pageSlug'])->assertSee(__('a11y.new_tab'));
});

it('does not block zoom (AX-16)', function (): void {
    foreach (['/', '/checkout'] as $url) {
        $viewport = a11yFirst((string) $this->withCookie('cart', $this->shop['cart']->token)->get($url)->getContent(), '//meta[@name="viewport"]');

        expect($viewport?->getAttribute('content'))->not->toContain('user-scalable')->not->toContain('maximum-scale');
    }
});

it('names statuses and actions of the account with their order (AX-17)', function (): void {
    signInCustomer($this, $this->shop['customer']);
    $order = $this->shop['customer']->orders()->firstOrFail();

    $this->get('/account/orders')->assertOk()->assertSee('<span class="sr-only">'.__('a11y.order_status').' </span>', false)
        ->assertSee(__('mobile.cabinet.open').': ', false);
    $this->get('/account/orders/'.$order->uuid)->assertOk()->assertSee('<span class="sr-only">: '.$order->number.'</span>', false);
});

it('keeps a draft of the page «Доступность сайта» that the shop never publishes by itself (AX-19)', function (): void {
    $page = Page::query()->where('slug', DefaultPageTemplates::ACCESSIBILITY_SLUG)->firstOrFail();

    expect($page->is_active)->toBeFalse()->and($page->content)->toContain(DefaultPageTemplates::MARKER)->toContain('WCAG 2.1');
    $this->get('/page/'.DefaultPageTemplates::ACCESSIBILITY_SLUG)->assertNotFound();

    expect(file_get_contents(base_path('docs/ACCESSIBILITY.md')))->toContain('WCAG 2.1');
});

it('walks only the own list of a menu with the arrows (AX-06)', function (): void {
    $script = (string) file_get_contents(resource_path('js/a11y.js'));

    // The category stands in the <ul> of the menu: an unscoped 'ul a' would match its own link.
    expect($script)->toContain("querySelectorAll(':scope > ul a')")->not->toContain("querySelectorAll('ul a')")
        ->toContain("querySelectorAll(':scope li a, :scope li button')");
});

it('keeps the keyboard focus after the filters reload the page and after a closed cookie banner (AX-06)', function (): void {
    $script = (string) file_get_contents(resource_path('js/a11y.js'));

    // The modality is taken at the choice itself, not at whatever key comes before the delayed submit.
    expect($script)->toContain("form.id !== 'filters-panel' || !choiceByKeyboard")
        ->toContain("addEventListener('change', () => (choiceByKeyboard = byKeyboard), true)")
        ->toContain('choiceByKeyboard && banner?.contains(document.activeElement)')->toContain("addEventListener('alpine:initialized'")
        ->toContain('window.shopLeaveBanner')
        ->and((string) file_get_contents(resource_path('css/app.css')))->toContain("#content[tabindex='-1']:focus")
        ->and((string) file_get_contents(resource_path('js/app.js')))->toContain('window.shopLeaveBanner?.(this.$root)');

    $this->get('/catalog/odezhda')->assertOk()->assertSee('id="filters-panel"', false);
});
