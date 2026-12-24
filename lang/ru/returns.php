<?php

declare(strict_types=1);

return [
    'reasons' => [
        'not_suitable' => 'Не подошёл',
        'defect' => 'Брак',
        'wrong_item' => 'Прислали не тот товар',
        'damaged' => 'Повреждён при доставке',
        'other' => 'Другое',
    ],

    'dispositions' => [
        'restock' => 'Вернуть на склад',
        'write_off' => 'Списать',
    ],

    'state' => [
        'none' => 'Без возврата',
        'partial' => 'Частичный возврат',
        'full' => 'Возврат',
    ],
];
