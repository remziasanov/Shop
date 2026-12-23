<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-81 (D-234): settings of TZ section 37. All five features and the manager interface are off after an update.
 * The carrier address templates are a starting point only; the owner checks them before switching tracking on (37.7).
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'reports_enabled' => false,
        'report_sale_mode' => 'placed',
        'reports_dashboard' => true,
        'reports_timezone' => null,
        'manual_order_enabled' => false,
        'manual_order_sources' => ['Телефон', 'Мессенджер', 'В магазине', 'Другое'],
        'manual_consent_text' => null,
        'manual_order_status' => 'new',
        'manual_notify_customer' => true,
        'manual_notify_shop' => false,
        'payments_enabled' => false,
        'payment_notify_paid' => false,
        'payment_notify_partial' => false,
        'payment_notify_refund' => false,
        'payment_show_to_customer' => false,
        'payment_telegram_button' => false,
        'tracking_enabled' => false,
        'shipping_carriers' => [
            ['code' => 'cdek', 'name' => 'СДЭК', 'url_template' => 'https://www.cdek.ru/ru/tracking?order_id={track}', 'active' => true],
            ['code' => 'pochta', 'name' => 'Почта России', 'url_template' => 'https://www.pochta.ru/tracking#{track}', 'active' => true],
            ['code' => 'boxberry', 'name' => 'Boxberry', 'url_template' => 'https://boxberry.ru/tracking-page?id={track}', 'active' => true],
            ['code' => 'yandex', 'name' => 'Яндекс Доставка', 'url_template' => null, 'active' => true],
            ['code' => 'other', 'name' => 'Другая', 'url_template' => null, 'active' => true],
        ],
        'tracking_required' => false,
        'tracking_notify_shipped' => true,
        'manager_field_enabled' => false,
        'saved_views_enabled' => false,
        'saved_views_hidden_presets' => [],
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('order_desk.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete('order_desk.'.$name);
        }
    }
};
