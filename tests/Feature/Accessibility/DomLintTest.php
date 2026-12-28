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

it('finds no markup problems on forms with errors (AX-03, AX-08)', function (): void {
    $shop = a11yShop();
    $problems = [];
    $pages = a11yFormErrorPages($this, $shop);
    a11yExtras($shop);
    $fragment = a11yCheckoutErrors($this, $shop);

    foreach ($pages as $name => $html) {
        expect($html)->toContain('aria-invalid="true"');
        $problems[$name] = A11yDom::lint($html);
    }

    $problems['checkout-errors'] = A11yDom::lint($fragment, page: false);

    expect(array_filter($problems))->toBe([]);
});

it('finds the offenders (the linter itself works, AX-03)', function (string $html, string $problem): void {
    expect(implode("\n", A11yDom::lint($html, page: false)))->toContain($problem);
})->with([
    'duplicate id' => ['<p id="a"></p><p id="a"></p>', 'duplicate-id #a'],
    'broken aria reference' => ['<button aria-controls="none">x</button>', 'broken-reference aria-controls'],
    'broken label reference' => ['<label for="none">x</label>', 'broken-reference for="none"'],
    'image' => ['<img src="/a.png">', 'img-without-alt'],
    'field name' => ['<input type="text" name="q">', 'field-without-name'],
    'autocomplete' => ['<input aria-label="x" name="email">', 'field-without-autocomplete'],
    'invalid without message' => ['<input aria-label="x" name="q" aria-invalid="true">', 'invalid-field-without-message'],
    'error without aria-invalid' => ['<input id="q" aria-label="x"><p id="q-error">e</p>', 'error-without-aria-invalid'],
    'control name' => ['<button><svg></svg></button>', 'control-without-name'],
    'noopener' => ['<a href="/" target="_blank">x (в новой вкладке)</a>', 'new-tab-without-noopener'],
    'new tab' => ['<a href="/" target="_blank" rel="noopener">x</a>', 'new-tab-not-announced'],
    'dialog' => ['<div role="dialog">x</div>', 'dialog-without-name'],
    'radio' => ['<label><input type="radio" name="r">x</label>', 'radio-outside-named-group'],
    'table' => ['<table><tr><td>1</td></tr></table>', 'table-without-th'],
    'tabindex' => ['<div tabindex="1">x</div>', 'positive-tabindex'],
    'aria-hidden' => ['<div aria-hidden="true"><a href="/">x</a></div>', 'focusable-in-aria-hidden'],
]);

it('finds the offenders of a whole page (AX-05)', function (string $html, string $problem): void {
    expect(implode("\n", A11yDom::lint($html)))->toContain($problem);
})->with([
    'language' => ['<html><body></body></html>', 'html-without-lang'],
    'title' => ['<html lang="ru"><head><title></title></head><body></body></html>', 'empty-title'],
    'main' => ['<html lang="ru"><body><main></main><main></main></body></html>', 'main-count 2'],
    'skip link' => ['<html lang="ru"><body><a href="/">x</a></body></html>', 'no-skip-link-first'],
    'heading gap' => ['<html lang="ru"><body><h1>a</h1><h3>b</h3></body></html>', 'heading-gap'],
    'h1' => ['<html lang="ru"><body><h2>a</h2></body></html>', 'h1-count 0'],
    'nav label' => ['<html lang="ru"><body><nav></nav></body></html>', 'nav-without-label'],
    'nav repeated' => ['<html lang="ru"><body><nav aria-label="a"></nav><nav aria-label="a"></nav></body></html>', 'nav-label-repeated'],
]);
