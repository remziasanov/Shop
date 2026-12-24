<?php

declare(strict_types=1);

return [
    'document_status' => [
        'draft' => 'Черновик',
        'posted' => 'Проведён',
        'cancelled' => 'Отменён',
    ],

    'settings' => [
        'title' => 'Склад и возвраты',
        'tabs' => [
            'journal' => 'Журнал',
            'receiving' => 'Приёмка',
            'stocktaking' => 'Инвентаризация',
            'low_stock' => 'Мало на складе',
            'returns' => 'Возвраты',
        ],
        'fields' => [
            'journal_enabled' => 'Журнал движения остатков',
            'journal_retention_months' => 'Хранить журнал, месяцев',
            'journal_retention_confirm' => 'Подтверждаю: при следующей очистке будет удалено строк журнала — :count',
            'adjustment_reasons' => 'Причины корректировки',
        ],
        'hints' => [
            'journal_enabled' => 'Показывает в админке движение остатков и корректировку. История записывается всегда, и с выключенным переключателем тоже.',
            'journal_retention_months' => '0 — хранить всегда, иначе не меньше 3.',
            'adjustment_reasons' => 'До 20 значений по 100 знаков.',
        ],
        'errors' => [
            'retention_min' => 'Укажите 0 (хранить всегда) или не меньше :min.',
        ],
    ],

    'errors' => [
        'untracked' => 'Для «:name» не ведётся учёт остатка: сначала включите учёт в карточке товара.',
        'negative' => 'Остаток «:name» сейчас :stock — после корректировки он стал бы меньше нуля.',
        'card' => 'У карточки с модификациями остаток складывается из модификаций.',
        'shortage' => 'Не хватает доступного остатка: :items.',
        'shortage_item' => ':name — доступно :available',
    ],
];
