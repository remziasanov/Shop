<?php

declare(strict_types=1);

// YML feed (FD-01…FD-13).
return [
    'fields' => [
        'feed_enabled' => 'Включить фид',
        'feed_category_mode' => 'Категории',
        'feed_category_ids' => 'Выбранные категории',
        'feed_in_stock_only' => 'Только товары в наличии',
        'feed_with_photo_only' => 'Только товары с фото',
        'feed_adult_mode' => 'Товары 18+',
        'feed_interval_hours' => 'Период пересборки',
        'feed_delivery' => 'Есть доставка',
        'feed_pickup' => 'Есть самовывоз',
        'feed_sales_notes' => 'Условия продажи (sales_notes)',
        'feed_company_name' => 'Название компании',
    ],

    'hints' => [
        'feed_category_ids' => 'Выбранная категория действует вместе с вложенными.',
        'feed_company_name' => 'Если пусто, берётся продавец из реквизитов.',
    ],

    'interval' => 'Каждые :hours ч',

    'category_modes' => [
        'all' => 'Все',
        'only' => 'Только выбранные',
        'except' => 'Все, кроме выбранных',
    ],

    'adult_modes' => [
        'skip' => 'Не выгружать',
        'mark' => 'Выгружать с пометкой',
    ],

    'statuses' => [
        'running' => 'Идёт сборка',
        'completed' => 'Собран',
        'empty' => 'Нет предложений',
        'skipped' => 'Пропущен',
        'failed' => 'Ошибка',
    ],

    'triggers' => [
        'schedule' => 'По расписанию',
        'import' => 'После импорта',
        'settings' => 'Изменение настроек',
        'manual' => 'Вручную',
    ],
];
