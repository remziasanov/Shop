<?php

declare(strict_types=1);

use App\Models\TelegramAccount;
use Illuminate\Http\UploadedFile;
use Tests\Support\A11yDom;

require_once __DIR__.'/../../../Support/a11y.php';
require_once __DIR__.'/../../../Support/telegram_miniapp.php';

/*
 * QO-06, QO-07: limits, accessibility and the Telegram mode.
 */

beforeEach(function (): void {
    quickOrderOn();
    sellable(['sku' => 'PG-1']);
});

it('answers 429 after 10 checks a minute (QO-06)', function (): void {
    quickCustomer();
    $component = quickParsed('PG-1');

    foreach (range(2, 10) as $i) {
        $component->call('parse')->assertOk();
    }

    $component->call('parse')->assertStatus(429);
});

it('answers 429 after 5 files an hour (QO-06)', function (): void {
    signInCustomer($this, quickCustomer());
    $file = fn () => ['file' => UploadedFile::fake()->createWithContent('a.csv', "PG-1;1\n")];

    foreach (range(1, 5) as $i) {
        $this->post('/quick-order/file', $file())->assertRedirect();
    }

    $this->post('/quick-order/file', $file())->assertStatus(429)->assertHeader('Retry-After');
});

it('counts a guest by the address (QO-06)', function (): void {
    quickOrderOn(['quick_order_guests' => true]);
    $component = quickParsed('PG-1');

    foreach (range(2, 10) as $i) {
        $component->call('parse');
    }

    quickParsed('PG-1')->assertStatus(429);
});

it('has no markup problems, with and without the Telegram mode, and announces the result (QO-07)', function (bool $telegram): void {
    signInCustomer($this, quickCustomer());

    if ($telegram) {
        $this->withSession(tgSession(TelegramAccount::factory()->create(['telegram_user_id' => 777])));
    }

    $page = (string) $this->withSession(['quick_order.rows' => [['sku' => 'PG-1', 'qty' => 2, 'bad' => false, 'all' => false, 'error' => null]]])
        ->get('/quick-order')->assertOk()->getContent();

    expect(A11yDom::lint($page))->toBe([])
        ->and($page)->toContain('data-announce-change="Результат проверки"')
        ->and($page)->toContain('data-quick-order-line="ready"');

    $errors = quickParsed('  ')->html();
    expect(A11yDom::lint($errors, page: false))->toBe([])->and($errors)->toContain('aria-invalid="true"');
})->with(['site' => false, 'telegram' => true]);
