<?php

declare(strict_types=1);

// Stage 37 (TZ 47.4, HN-10, HN-11): the «Справка» page and the header search. Article texts are Markdown files in
// resources/help/ru.
return [
    'page' => [
        'title' => 'Справка',
        'intro' => 'Как настроить и вести магазин. Показаны статьи о тех разделах, которые Вам доступны.',
        'search' => 'Поиск по справке',
        'found' => 'Найдено',
        'nothing' => 'Ничего не найдено. Попробуйте другое слово.',
        'back' => 'К оглавлению',
    ],

    'more' => 'Подробнее в справке',

    'search' => [
        'where' => 'Где',
        'section' => 'Раздел',
        'location' => 'Настройки → :page',
        'groups' => [
            'settings' => 'Настройки',
            'features' => 'Функции',
            'help' => 'Справка',
        ],
    ],

    'articles' => [
        'orders-reports' => 'Заказы и отчёты',
        'companies' => 'Компании',
        'price-lists' => 'Цены по договору',
        'deferred-payment' => 'Отсрочка платежа',
        'quick-order' => 'Быстрый заказ',
        'delivery' => 'Доставка',
        'bundles' => 'Комплекты и «Купите вместе»',
        'warehouse' => 'Склад и возвраты',
        'discounts' => 'Автоскидки',
        'reviews' => 'Отзывы о товарах',
        'promotion' => 'Продвижение: Метрика, фид, поисковики',
        'mailings' => 'Рассылки и возврат покупателей',
        'certificates' => 'Сертификаты, бонусы и «Приведи друга»',
        'blog' => 'Блог, подборки и блоки',
        'webhooks' => 'Вебхуки',
        'api' => 'API для учётной программы',
        'exchange' => 'Обмен с учётной программой',
        'automation' => 'Правила и метки',
        'appearance' => 'Оформление витрины',
        'accessibility' => 'Доступность сайта',
        'security' => 'Безопасность: вход по коду и журнал входов',
        'cookie' => 'Cookie: баннер и согласия',
        'sign-in' => 'Вход в админ-панель',
        'cron' => 'Планировщик (cron)',
        'server' => 'Хостинг и сервер',
        'hints' => 'Подсказки в админ-панели',
    ],
];
