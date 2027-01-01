<?php

declare(strict_types=1);

// «Настройки → Продвижение» (NF-73): the page, its tabs and the «Поисковые системы и ИИ» tab. The other tabs keep their
// strings in feed.php, indexnow.php and analytics.php.
return [
    'title' => 'Продвижение',

    'tabs' => [
        'feed' => 'Товарный фид',
        'indexnow' => 'IndexNow',
        'search' => 'Поисковые системы и ИИ',
        'metrika' => 'Яндекс Метрика',
        'source' => 'Источники заказов',
    ],

    'search' => [
        'fields' => [
            'llms_enabled' => 'Отдавать llms.txt',
            'llms_intro' => 'Вводный текст llms.txt',
        ],
        'hints' => [
            'llms_intro' => 'До 2000 знаков. Если пусто, используется описание главной страницы из настроек SEO.',
            'llms_enabled' => 'Файл llms.txt описывает магазин для сервисов с искусственным интеллектом. По умолчанию включено.',
        ],
    ],
];
