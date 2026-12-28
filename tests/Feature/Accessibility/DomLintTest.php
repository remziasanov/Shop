<?php

declare(strict_types=1);

use App\Models\TelegramAccount;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../Support/a11y.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';

/*
 * AX-03 (D-383): the rendered storefront pages in both layouts, as a guest and as a signed-in customer, parsed with
 * DOMDocument.
 */

it('finds no markup problems on the storefront pages (AX-03, AX-05, AX-08)', function (bool $extras, bool $telegram): void {
    $shop = a11yShop();
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $pages = $extras ? a11yExtras($shop) : a11yPages($shop);
    $problems = [];

    foreach ($pages as $name => [$url, $signed]) {
        $this->flushSession();
        app('auth')->forgetGuards();

        if ($signed) {
            signInCustomer($this, $shop['customer']);
        }

        if ($telegram) {
            $this->withSession(tgSession($account));
        }

        $response = $this->withCookie('cart', $shop['cart']->token)->get($url);

        if ($response->getStatusCode() >= 300 && $response->getStatusCode() < 400) {
            continue;
        }

        // The next pages of the reviews are a fragment of list items, not a document.
        foreach (A11yDom::lint((string) $response->getContent(), page: $name !== 'reviews-page') as $problem) {
            $problems[$problem][] = $name;
        }
    }

    expect(array_map(fn (array $pages): string => implode(',', array_slice($pages, 0, 3)), $problems))->toBe([]);
})->with([
    'site' => [false, false],
    'site with every option' => [true, false],
    'telegram' => [false, true],
    'telegram with every option' => [true, true],
]);
