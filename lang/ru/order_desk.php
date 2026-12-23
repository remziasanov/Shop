<?php

declare(strict_types=1);

// «Настройки → Заказы и отчёты» (NF-81, TZ section 37): the page, its tabs and the labels of its enums. The screens of
// the features keep their own strings (reports.php, payments.php, …).
return [
    'title' => 'Заказы и отчёты',

    'tabs' => [
        'reports' => 'Отчёты',
        'manual_order' => 'Заказ вручную',
        'payments' => 'Оплата',
        'tracking' => 'Трек-номер',
        'manager' => 'Менеджер',
        'views' => 'Представления',
    ],

    'features' => [
        'reports' => 'отчёты продаж',
        'manual_order' => 'заказ вручную',
        'payments' => 'отметка оплаты',
        'tracking' => 'трек-номер',
        'saved_views' => 'сохранённые представления',
        'manager_field' => 'ответственный менеджер',
    ],

    'fields' => [
        'reports_enabled' => 'Отчёты продаж',
        'report_sale_mode' => 'Считать продажей',
        'reports_dashboard' => 'Показывать продажи на дашборде',
        'manual_order_enabled' => 'Создание заказа вручную',
        'manual_order_sources' => 'Откуда заказ',
        'manual_consent_text' => 'Текст для получения согласия',
        'manual_order_status' => 'Статус нового заказа',
        'manual_notify_customer' => '«Уведомить покупателя» отмечено по умолчанию',
        'manual_notify_shop' => 'Сообщать в рабочий чат и на почту о заказах, созданных вручную',
        'payments_enabled' => 'Отметка оплаты',
        'payment_notify_paid' => 'Писать покупателю: оплата получена полностью',
        'payment_notify_partial' => 'Писать покупателю: получена частичная оплата',
        'payment_notify_refund' => 'Писать покупателю: оформлен возврат',
        'payment_show_to_customer' => 'Показывать статус оплаты покупателю',
        'payment_telegram_button' => 'Кнопка «Оплачен» в Telegram',
        'tracking_enabled' => 'Трек-номер отправления',
        'tracking_required' => 'Требовать трек-номер при отправке',
        'tracking_notify_shipped' => 'Сообщать покупателю об отправке',
        'shipping_carriers' => 'Службы доставки',
        'carrier_code' => 'Код',
        'carrier_name' => 'Название',
        'carrier_url_template' => 'Шаблон ссылки отслеживания',
        'carrier_active' => 'Активна',
        'manager_field_enabled' => 'Ответственный менеджер',
        'saved_views_enabled' => 'Сохранённые представления',
    ],

    'hints' => [
        'manager_field_enabled' => 'Колонка, фильтры и действие «Ответственный» в обращениях. Сам ответственный записывается и при выключенном переключателе.',
        'report_sale_mode' => 'Смена режима пересчитывает все отчёты.',
        'manual_order_sources' => 'До 20 значений по 50 знаков.',
        'manual_consent_text' => 'Если пусто, используется текст по умолчанию. Проверьте у юриста.',
        'payment_telegram_button' => 'Требует включённых кнопок сотрудника на странице «Telegram».',
        'carrier_code' => 'Латиница в нижнем регистре, цифры, дефис и подчёркивание. Не меняйте после создания.',
        'carrier_url_template' => 'Адрес с https:// и {track} на месте номера. Проверьте на сайте службы.',
    ],

    'sale_mode' => [
        'placed' => 'Все заказы, кроме отменённых',
        'confirmed' => 'Подтверждённые и дальше',
        'completed' => 'Только выполненные',
    ],

    'dimension' => [
        'total' => 'Итого',
        'channel' => 'Канал',
        'source' => 'Источник',
        'campaign' => 'Кампания',
        'group' => 'Группа покупателей',
        'promo' => 'Промокод',
        'manager' => 'Менеджер',
        'payment' => 'Оплата',
        'customer_kind' => 'Покупатели',
    ],

    'consent_source' => [
        'form' => 'Форма на сайте',
        'verbal' => 'Устно по телефону',
        'messenger' => 'В переписке',
        'in_person' => 'Лично',
    ],

    'table' => [
        'orders' => 'Обращения',
        'products' => 'Товары',
    ],
];
