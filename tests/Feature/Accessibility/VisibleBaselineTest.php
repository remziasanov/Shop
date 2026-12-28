<?php

declare(strict_types=1);

use App\Models\TelegramAccount;
use Tests\Support\A11yDom;
use Tests\TestCase;

require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

/**
 * AX-02, NF-163: with the four accessibility settings off the storefront looks as before stage 35. The fixtures in
 * tests/Fixtures/stage35-visible were recorded from the markup before the accessibility work; they hold only what is
 * visible (see A11yDom::visible). Run with UPDATE_A11Y_SNAPSHOTS=1 only for an intended change of the look.
 *
 * To record them from main: copy tests/Support/{A11yDom,a11y}.php and this file into a checkout of main, run this test
 * there with UPDATE_A11Y_SNAPSHOTS=1 and A11Y_STYLES_FROM=<the root of this branch>, and copy the files back.
 */
it('looks the same as before the accessibility stage while the settings are off (AX-02, NF-163)', function (): void {
    $shop = a11yShop();
    $pages = a11yPages($shop);
    $telegram = TelegramAccount::factory()->create(['telegram_user_id' => 777]);

    foreach (['tg-home' => '/', 'tg-product' => '/product/futbolka', 'tg-cart' => '/cart', 'tg-checkout' => '/checkout'] as $name => $url) {
        $pages[$name] = [$url, false, true];
    }

    $differences = visibleDifferences($this, $shop, $pages, $telegram);
    $differences = [...$differences, ...visibleDifferences($this, $shop, a11yExtras($shop), $telegram)];

    // Forms with errors: the error styles select on attributes of the fields.
    $register = a11yFormErrorPages($this, $shop)['register-errors'];
    $checkout = a11yCheckoutErrors($this, $shop);

    // The one accepted change of the look (D-393): region, city and postal code now carry aria-invalid like every other
    // field, so they get the red border. Main had no such attribute there; it is taken out for exactly these three.
    if (getenv('UPDATE_A11Y_SNAPSHOTS') !== '1') {
        $checkout = (string) preg_replace('/(<(?:select|input) id="co-(?:region|city|postal)"[^>]*?) aria-invalid="true"/', '$1', $checkout, -1, $allowed);
        expect($allowed)->toBe(3);
    }

    foreach (['register-errors' => $register, 'checkout-errors' => $checkout] as $name => $html) {
        $differences = [...$differences, ...compareVisible($name, 200, $html)];
    }

    expect($differences)->toBe([]);
});

/**
 * @param  array<string, mixed>  $shop
 * @param  array<string, array<int, mixed>>  $pages
 * @return list<string>
 */
function visibleDifferences(TestCase $test, array $shop, array $pages, TelegramAccount $telegram): array
{
    $differences = [];

    foreach ($pages as $name => $page) {
        [$url, $signed] = $page;
        $test->flushSession();
        app('auth')->forgetGuards();

        if ($signed) {
            signInCustomer($test, $shop['customer']);
        }

        if ($page[2] ?? false) {
            $test->withSession(tgSession($telegram));
        }

        $response = $test->withCookie('cart', $shop['cart']->token)->get($url);
        $differences = [...$differences, ...compareVisible($name, $response->getStatusCode(), (string) $response->getContent())];
    }

    return $differences;
}

/**
 * @return list<string> the name of the page when it differs from its fixture
 */
function compareVisible(string $name, int $status, string $html): array
{
    $visible = 'status: '.$status."\n".A11yDom::visible($html);

    // Main has no such attribute. It changes nothing by itself: the only rule, `[data-flyout][data-closed] > ul`,
    // needs `data-closed`, which the script sets after Esc.
    if (getenv('UPDATE_A11Y_SNAPSHOTS') !== '1') {
        $visible = str_replace(' data-flyout=""', '', $visible);
    }
    $file = __DIR__.'/../../Fixtures/stage35-visible/'.$name.'.txt';

    if (getenv('UPDATE_A11Y_SNAPSHOTS') === '1') {
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $visible);
    }

    if ($visible === (string) @file_get_contents($file)) {
        return [];
    }

    if (getenv('A11Y_DIFF') !== false) {
        file_put_contents(getenv('A11Y_DIFF').'/'.$name.'.txt', $visible);
    }

    return [$name];
}
