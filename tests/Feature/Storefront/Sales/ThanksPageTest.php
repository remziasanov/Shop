<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\TelegramAccount;
use App\Support\TelegramMode;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->withoutVite();
});

it('shows the order by its UUID with items, totals, delivery and the thank-you text, not indexed (SF-47)', function () {
    sales(['thanks_order_text' => 'Спасибо, ждите звонка!']);
    $order = Order::factory()->create(['delivery_method' => 'Курьерская доставка', 'delivery_address' => 'г. Тест, ул. 1', 'delivery_price' => '300.00', 'items_total' => '1000.00', 'total' => '1300.00']);
    OrderItem::factory()->create(['order_id' => $order->id, 'name' => 'Лампа Сфера', 'qty' => 2, 'price' => '500.00', 'total' => '1000.00']);

    $this->get(route('order.thanks', $order->uuid))->assertOk()
        ->assertSee($order->number)
        ->assertSee('Лампа Сфера')
        ->assertSee('Курьерская доставка')
        ->assertSee('г. Тест, ул. 1')
        ->assertSeeText("1\u{202F}300\u{00A0}₽")
        ->assertSee('Спасибо, ждите звонка!')
        ->assertSee('noindex', false);
});

it('answers 404 for an unknown or malformed identifier', function () {
    $this->get(route('order.thanks', (string) Str::uuid()))->assertNotFound();
    $this->get('/order/12')->assertNotFound();
});

it('closes an old link for everybody but its author when a term is set (SF-47)', function () {
    sales();
    $author = makeCustomer();
    $order = Order::factory()->create(['created_at' => now()->subDays(31)]);
    $order->forceFill(['customer_id' => $author->id])->save();
    $url = route('order.thanks', $order->uuid);

    // No term by default.
    $this->get($url)->assertOk();

    sales(['thanks_link_days' => 30]);
    $this->get($url)->assertNotFound();
    // The session that opened it before shows no data of it any more.
    $this->get(route('order.thanks.session'))->assertOk()->assertDontSee($order->number);

    signInCustomer($this, makeCustomer(['email' => 'other@example.com']));
    $this->get($url)->assertNotFound();

    nextRequest();
    signInCustomer($this, $author);
    $this->get($url)->assertOk()->assertSee($order->number);
    $this->get(route('order.thanks.session'))->assertOk()->assertSee($order->number);
});

it('keeps a fresh link open and opens an old one in the Mini App of its account (SF-47)', function () {
    sales(['thanks_link_days' => 30]);
    $this->get(route('order.thanks', Order::factory()->create(['created_at' => now()->subDays(29)])->uuid))->assertOk();

    $account = TelegramAccount::factory()->create();
    $order = Order::factory()->create(['created_at' => now()->subDays(60)]);
    $order->forceFill(['telegram_account_id' => $account->id])->save();

    $this->get(route('order.thanks', $order->uuid))->assertNotFound();
    $this->withSession([TelegramMode::SESSION_KEY => true, TelegramMode::ACCOUNT_KEY => $account->id])
        ->get(route('order.thanks', $order->uuid))->assertOk();
});
