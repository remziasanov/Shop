<?php

declare(strict_types=1);

return [
    'production_refused' => 'Демо-данные нельзя создавать в production. Если вы уверены, запустите команду с флагом --force.',
    'fresh_done' => 'Удалено демо-данных: товаров — :products, категорий — :categories.',
    'summary_title' => 'Демо-данные готовы',
    'categories' => 'Категории: создано :created, обновлено :updated.',
    'products' => 'Товары: создано :created, обновлено :updated.',
    'wholesale' => 'Версия 2.0: оптовых цен :prices, модификаций создано :variants, промо создано :promo, наборов фильтров :filters.',
    'images' => 'Фото: создано :created, пропущено (уже есть) :skipped.',
    'images_disabled' => 'Фото: пропущены (--no-images).',
    'warning' => 'Предупреждение: :message',
    'production_receipts' => 'Демо-приёмки и возвраты меняют остатки демо-товаров.',
    'warehouse_need_staff' => 'Демо-приёмки, инвентаризация и возвраты пропущены: нет администратора.',
    'orders_need_staff' => 'Демо-заказы вручную пропущены, оплаты не отмечены: нет администратора. Создайте его (php artisan shop:create-admin) и выполните shop:demo --fresh.',
    'expired_reservation_skipped' => 'Истёкший демо-резерв пропущен: в магазине есть давно просроченный резерв, а демо не должно закрывать настоящие резервы. Дождитесь его снятия по расписанию и выполните shop:demo ещё раз.',
    'warnings_count' => 'Предупреждений: :count.',
    'invalid_limit' => 'Параметр --limit должен быть положительным целым числом.',
    'loyalty_need_staff' => 'Демо-сертификаты и баллы не созданы: нужен администратор (php artisan shop:create-admin).',
    'certificate_codes' => 'Коды демо-сертификатов (показываются один раз, нигде не сохраняются):',
];
