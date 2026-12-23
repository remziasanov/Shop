<?php

declare(strict_types=1);

// Sales reports (TZ section 37.1): the «Отчёты» page, the dashboard block, the maintenance actions and the Excel file.
return [
    'title' => 'Отчёты',

    'tabs' => [
        'overview' => 'Обзор',
        'products' => 'Товары',
        'categories' => 'Категории',
        'channels' => 'Каналы',
        'sources' => 'Источники',
        'groups' => 'Группы покупателей',
        'promo' => 'Промокоды',
        'managers' => 'Менеджеры',
        'payments' => 'Оплата',
        'customers' => 'Покупатели',
    ],

    'presets' => [
        'today' => 'Сегодня',
        'yesterday' => 'Вчера',
        '7d' => '7 дней',
        '30d' => '30 дней',
        'this_month' => 'Этот месяц',
        'last_month' => 'Прошлый месяц',
        'quarter' => 'Этот квартал',
        'year' => 'Этот год',
        'custom' => 'Свой период',
    ],

    'granularity' => [
        'auto' => 'Автоматически',
        'day' => 'По дням',
        'week' => 'По неделям',
        'month' => 'По месяцам',
    ],

    'filters' => [
        'period' => 'Период',
        'from' => 'С',
        'to' => 'По',
        'granularity' => 'Детализация',
        'compare' => 'Сравнить с предыдущим периодом',
        'sort' => 'Сортировка',
        'category' => 'Категория',
        'all_categories' => 'Все категории',
        'collapse' => 'Свернуть модификации в карточку',
    ],

    'metrics' => [
        'revenue' => 'Выручка',
        'orders' => 'Заказы',
        'average' => 'Средний чек',
        'qty' => 'Единиц товара',
        'discount' => 'Скидки',
        'delivery' => 'Доставка',
        'goods' => 'Товары',
        'cost' => 'Себестоимость',
        'margin' => 'Маржа',
        'margin_percent' => 'Маржа, %',
    ],

    'columns' => [
        'product' => 'Товар',
        'variant' => 'Модификация',
        'sku' => 'Артикул',
        'category' => 'Категория',
        'share' => 'Доля',
        'value' => 'Значение',
        'period' => 'Период',
        'campaigns' => 'Кампании',
        'repeat_share' => 'Доля повторных продаж: :percent',
    ],

    'labels' => [
        'total' => 'Итого',
        'other' => 'Прочие',
        'new' => 'Новые',
        'repeat' => 'Повторные',
        'new_value' => 'новое',
        'unknown_source' => 'Не определён',
        'manual_source' => 'Вручную: :source',
        'no_campaign' => 'Без кампании',
        'guest' => 'Гость',
        'no_promo' => 'Без промокода',
        'no_manager' => 'Не назначен',
        'deleted_group' => 'Удалённая группа',
        'deleted_manager' => 'Удалённый сотрудник',
        'no_category' => 'Без категории',
        'deleted_products' => 'Удалённые товары',
    ],

    'state' => [
        'as_of' => 'Данные на :time',
        'incomplete' => 'Данные неполные',
        'progress' => 'Пересчитано :done из :total дней',
        'zone' => 'Отчёты посчитаны в часовом поясе :stored, а сейчас пояс приложения :current. Пересчитайте все дни.',
        'coverage' => 'Учтено себестоимостью: :percent выручки',
        'empty' => 'Нет продаж за выбранный период.',
    ],

    'chart' => [
        'heading' => 'Выручка и заказы',
        'customers' => 'Выручка новых и повторных покупателей',
    ],

    'dashboard' => [
        'heading' => 'Продажи',
        'today' => 'Выручка сегодня',
        'week' => 'Выручка за 7 дней',
        'average' => 'Средний чек за 30 дней',
        'orders' => 'Заказов: :count',
        'all' => 'Все отчёты',
    ],

    'actions' => [
        'refresh' => 'Обновить',
        'export' => 'Скачать Excel',
        'rebuild' => 'Пересчитать всё',
        'backfill_costs' => 'Заполнить себестоимость прошлых заказов',
        'backfill_costs_warning' => 'В позиции без себестоимости будут подставлены сегодняшние закупочные цены, а не те, что действовали в день заказа. Отменить это нельзя.',
        'assign_managers' => 'Заполнить ответственных по истории статусов',
    ],

    'notifications' => [
        'refresh_queued' => 'Сегодняшний день поставлен на пересчёт.',
        'too_often' => 'Обновлять можно не чаще раза в минуту.',
        'rebuild_queued' => 'Полный пересчёт поставлен в очередь.',
        'backfill_queued' => 'Заполнение себестоимости поставлено в очередь.',
        'assign_queued' => 'Заполнение ответственных поставлено в очередь.',
    ],

    'command' => [
        'disabled' => 'Отчёты продаж выключены.',
        'queued' => 'Пересчёт поставлен в очередь.',
        'clean' => 'Дней для пересчёта нет.',
        'marked' => 'Дни помечены для пересчёта.',
        'rebuild_queued' => 'Полный пересчёт поставлен в очередь.',
        'assign_queued' => 'Заполнение ответственных поставлено в очередь.',
    ],

    'export' => [
        'previous_orders' => 'Заказы, предыдущий период',
        'previous_revenue' => 'Выручка, предыдущий период',
        'sheets' => [
            'dynamics' => 'Динамика',
            'products' => 'Товары',
            'categories' => 'Категории',
            'channels' => 'Каналы',
            'sources' => 'Источники',
            'campaigns' => 'Кампании',
            'groups' => 'Группы',
            'promo' => 'Промокоды',
            'managers' => 'Менеджеры',
            'customers' => 'Покупатели',
            'payments' => 'Оплата',
        ],
    ],
];
