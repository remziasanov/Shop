<?php

declare(strict_types=1);

return [
    'tabs' => [
        'contract_prices' => 'Цены по договору',
        'companies' => 'Компании',
        'credit' => 'Отсрочка',
        'quick_order' => 'Быстрый заказ',
    ],
    'errors' => [
        'payments_required' => 'Отсрочка считает долг по отметкам оплаты: сначала включите «Отметку оплаты» (Настройки → Заказы и отчёты).',
    ],
    'settings' => [
        'contract_prices_enabled' => 'Цены по договору',
        'contract_price_mode' => 'Как действует договорная цена',
        'contract_expiry_notice_days' => 'Напомнить об окончании прайс-листа за, дней (0 — не напоминать)',
        'companies_enabled' => 'Несколько компаний и сотрудники',
        'companies_per_customer' => 'Компаний у одного покупателя',
        'company_members_max' => 'Участников в компании',
        'company_group_source' => 'Чья группа действует при покупке от компании',
        'company_points' => 'Кому идут баллы по заказам компании',
        'company_invites_need_approval' => 'Подтверждать новых участников сотрудником магазина',
        'company_invites_per_day' => 'Приглашений в сутки на весь магазин',
        'credit_enabled' => 'Отсрочка платежа',
        'credit_due_from' => 'Срок оплаты считается',
        'credit_block_overdue' => 'Не давать новую отсрочку при просрочке',
        'credit_reminders' => 'Напоминания покупателям',
        'credit_remind_before_days' => 'Напоминать за, дней до срока',
        'credit_staff_digest' => 'Сводка просрочек сотрудникам',
        'quick_order_enabled' => 'Быстрый заказ',
        'quick_order_groups' => 'Кому доступен (группы)',
        'quick_order_guests' => 'Доступен гостям',
        'quick_order_in_header' => 'Ссылка в шапке',
        'quick_order_max_lines' => 'Строк в списке',
        'quick_order_file_rows' => 'Строк в файле',
        'quick_order_cart_lines' => 'Позиций в корзине после добавления',
    ],
    'hints' => [
        'contract_prices_enabled' => 'Прайс-лист, назначенный покупателю или компании.',
        'companies_enabled' => 'Несколько юридических лиц и сотрудники компании.',
        'company_invites_need_approval' => 'Приглашённый становится участником только после подтверждения.',
        'credit_enabled' => 'Оплата заказа позже в пределах лимита.',
        'credit_block_overdue' => 'Действует при включённой отсрочке.',
        'credit_reminders' => 'Письмо и сообщение в Telegram.',
        'credit_staff_digest' => 'Без имён и телефонов.',
        'quick_order_enabled' => 'Корзина по списку артикулов или из файла.',
        'quick_order_groups' => 'Пустой список — всем вошедшим покупателям.',
        'quick_order_guests' => 'Иначе только вошедшим.',
        'quick_order_in_header' => 'Кроме кабинета и корзины.',
    ],
    'options' => [
        'contract_price_mode' => [
            'fixed' => 'Действует всегда',
            'best' => 'Меньшая из договорной и обычной',
        ],
        'company_group_source' => [
            'owner' => 'Группа руководителя',
            'own' => 'Группа самого участника',
        ],
        'company_points' => [
            'buyer' => 'Тому, кто оформил',
            'none' => 'Не начислять',
        ],
        'credit_due_from' => [
            'completed' => 'От выполнения заказа',
            'created' => 'От оформления',
        ],
    ],
];
