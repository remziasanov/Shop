<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\OrderItem;
use App\Settings\NotificationSettings;
use App\Settings\TelegramSettings;

/**
 * @param  array<string, mixed>  $values
 */
function notif(array $values = []): NotificationSettings
{
    $settings = app(NotificationSettings::class);
    $settings->notify_emails = ['shop@example.com'];
    $telegram = app(TelegramSettings::class);
    $telegram->enabled = true;
    $telegram->bot_token = '123456:SECRET-token_abc';
    $telegram->work_chat_id = '-1001';
    $telegram->save();

    foreach (['notify_shop_email', 'notify_shop_telegram', 'notify_customer_new', 'notify_customer_status', 'notify_reservation_expiring', 'notify_reservation_expired', 'notify_event_order', 'notify_event_reservation', 'notify_event_inquiry'] as $toggle) {
        $settings->{$toggle} = true;
    }

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

function newOrder(array $attributes = [], string $state = 'order'): Order
{
    $order = Order::factory()->{$state}()->create(array_merge(['customer_email' => 'buyer@example.com'], $attributes));
    OrderItem::factory()->create(['order_id' => $order->id, 'name' => 'Чайник', 'qty' => 2, 'price' => '500.00', 'total' => '1000.00']);
    $order->forceFill(['items_total' => '1000.00', 'total' => '1000.00'])->save();

    return $order;
}
