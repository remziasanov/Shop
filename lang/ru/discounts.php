<?php

declare(strict_types=1);

// Stage 27, TZ section 38 (DS). Task B adds the texts of the cart, the product page hints and the admin resource.
return [

    'title' => 'Автоскидки',
    'default_public_name' => 'Автоматическая скидка',

    'types' => [
        'percent' => 'Процент',
        'fixed' => 'Сумма',
        'nth_item' => 'Каждый N-й товар со скидкой',
    ],

    'floors' => [
        'none' => 'Ноль (позиция может стать бесплатной)',
        'cost' => 'Закупочной цены',
    ],

    'settings' => [
        'title' => 'Автоскидки',
        'tabs' => [
            'general' => 'Общее',
        ],
        'fields' => [
            'enabled' => 'Автоматические скидки',
            'floor' => 'Не опускать цену ниже',
        ],
        'hints' => [
            'enabled' => 'Пока выключено, правила не вычисляются; завести и проверить их можно заранее.',
            'floor' => 'Ограничение по закупочной цене действует только у позиций, где она заполнена.',
        ],
    ],
];
