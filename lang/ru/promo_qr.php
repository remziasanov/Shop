<?php

declare(strict_types=1);

// QR codes of promo links (PM-28…PM-31).
return [
    'action' => 'QR-код',
    'title' => 'QR-код ссылки «:name»',
    'close' => 'Закрыть',
    'address' => 'Адрес в коде',
    'size' => 'Размер PNG',
    'size_option' => ':size × :size px',
    'download_png' => 'Скачать PNG',
    'download_svg' => 'Скачать SVG',
    'preview_alt' => 'QR-код: :url',
    'warning' => 'Код сформирован, но ссылка сейчас не работает: :reason.',
    'targets' => [
        'site' => 'Сайт',
        'telegram' => 'Telegram',
    ],
];
