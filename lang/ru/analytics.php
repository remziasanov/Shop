<?php

declare(strict_types=1);

// Yandex Metrika and the traffic source of orders (AN-01…AN-19).
return [
    'fields' => [
        'metrika_enabled' => 'Включить счётчик',
        'metrika_counter_id' => 'Номер счётчика',
        'metrika_ecommerce' => 'Электронная коммерция',
        'metrika_webvisor' => 'Вебвизор',
        'metrika_miniapp' => 'Считать посещения в Mini App',
        'metrika_require_consent' => 'Загружать только после согласия с cookie',
        'source_enabled' => 'Запоминать источник заказа',
    ],

    'hints' => [
        'metrika_counter_id' => 'Только цифры, до 12 знаков.',
        'metrika_webvisor' => 'Записывает действия посетителя. Включайте после согласования текста политики.',
    ],
];
