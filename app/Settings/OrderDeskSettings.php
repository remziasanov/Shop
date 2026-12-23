<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\OrderStatus;
use App\Enums\ReportSaleMode;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Заказы и отчёты» (NF-81, D-234): the five features of TZ section 37 and the interface of the
 * responsible manager. Every switch is off after an update; switching one off hides its interface and stops its background work but never deletes data.
 */
class OrderDeskSettings extends Settings
{
    /** RP-01: sales reports. */
    public bool $reports_enabled;

    // RP-02: which orders count as a sale. A doc block without `@var` would switch off the enum cast, so this is a line comment.
    public ReportSaleMode $report_sale_mode;

    /** RP-15: the «Продажи» widget on the dashboard (acts only while reports are on). */
    public bool $reports_dashboard;

    /** RP-03: the time zone the aggregates were calculated in. Written by the report builder only, not a form field. */
    public ?string $reports_timezone;

    /** DO-01: creating an order by hand. */
    public bool $manual_order_enabled;

    /**
     * DO-03: the choices of «Откуда заказ», up to 20 of 50 characters.
     *
     * @var list<string>
     */
    public array $manual_order_sources;

    /** DO-07: the text the staff member reads to the customer; null = the default from lang/ru. */
    public ?string $manual_consent_text;

    // DO-10: status of a new manual order, `new` or `confirmed` (a line comment for the same reason).
    public OrderStatus $manual_order_status;

    /** DO-11: «Уведомить покупателя» is ticked by default. */
    public bool $manual_notify_customer;

    /** DO-11: tell the shop (mail and work chat) about manual orders too. */
    public bool $manual_notify_shop;

    /** PS-01: payment marks. */
    public bool $payments_enabled;

    /** PS-07: notify the customer of a payment in full. */
    public bool $payment_notify_paid;

    public bool $payment_notify_partial;

    public bool $payment_notify_refund;

    /** PS-08: show the payment status in the customer cabinet. */
    public bool $payment_show_to_customer;

    /** PS-09: the «Оплачен» button in the staff Telegram messages. */
    public bool $payment_telegram_button;

    /** TR-01: tracking numbers. */
    public bool $tracking_enabled;

    /**
     * TR-02: the delivery services in display order, up to 20. `url_template` holds `{track}` once, or null.
     *
     * The settings package cannot parse an array shape in `@var`, so the shape is given to PHPStan only.
     *
     * @phpstan-var list<array{code: string, name: string, url_template: string|null, active: bool}>
     */
    public array $shipping_carriers;

    /** TR-05: a service and a number are required to set the status «Отправлен». */
    public bool $tracking_required;

    /** TR-06: mail the customer about «Отправлен» (acts only while tracking is on). */
    public bool $tracking_notify_shipped;

    /**
     * RP-12: shows the responsible manager (column, filters, card action, export column, «Мои» view).
     * `orders.manager_id` is written whether this is on or not.
     */
    public bool $manager_field_enabled;

    /** RP-18: saved table views. */
    public bool $saved_views_enabled;

    /**
     * RP-19: codes of the ready-made views the administrator has hidden (empty = all shown, later ones included).
     *
     * @var list<string>
     */
    public array $saved_views_hidden_presets;

    public static function group(): string
    {
        return 'order_desk';
    }
}
