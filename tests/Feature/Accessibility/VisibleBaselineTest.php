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
        $visible = A11yDom::visible((string) $response->getContent());
        $file = __DIR__.'/../../Fixtures/stage35-visible/'.$name.'.txt';

        if (getenv('UPDATE_A11Y_SNAPSHOTS') === '1') {
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, 'status: '.$response->getStatusCode()."\n".$visible);
        }

        if ('status: '.$response->getStatusCode()."\n".$visible !== (string) @file_get_contents($file)) {
            $differences[] = $name;

            if (getenv('A11Y_DIFF') !== false) {
                file_put_contents(getenv('A11Y_DIFF').'/'.$name.'.txt', 'status: '.$response->getStatusCode()."\n".$visible);
            }
        }
    }

    return $differences;
}
