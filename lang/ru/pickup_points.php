<?php

declare(strict_types=1);

// PP-06: the list of pickup points in the admin panel.
return [
    'singular' => 'Пункт выдачи',
    'plural' => 'Пункты выдачи',
    'type' => ['office' => 'Пункт выдачи', 'locker' => 'Постамат'],
    'fields' => [
        'carrier' => 'Служба',
        'type' => 'Тип',
        'city' => 'Город',
        'region' => 'Регион',
        'address' => 'Адрес',
        'work_time' => 'Режим работы',
        'is_active' => 'Активен',
        'hidden' => 'Скрыт',
        'synced_at' => 'Обновлён',
    ],
    'actions' => ['hide' => 'Скрыть на витрине', 'show' => 'Показывать на витрине'],
];
