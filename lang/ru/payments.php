<?php

declare(strict_types=1);

// PS: payment status and the operations journal of a request (admin, cabinet, mail and messages).
return [
    'status' => [
        'unpaid' => 'Не оплачен',
        'partial' => 'Оплачен частично',
        'paid' => 'Оплачен',
        'refunded' => 'Возвращён',
    ],
    'kind' => [
        'payment' => 'Оплата',
        'refund' => 'Возврат',
    ],

    'title' => 'Оплата',
    'column' => 'Оплата',
    'filter' => 'Оплата',
    'paid_of' => 'Оплачено :paid из :total',
    'remaining' => 'Остаток к оплате: :amount',
    'overpaid' => 'Переплата :amount',
    'not_required' => 'Оплата не требуется',
    'not_receipt' => 'Это уведомление не является кассовым чеком.',
    'other_method' => 'Другое',

    'actions' => [
        'group' => 'Оплата',
        'mark_paid' => 'Отметить оплаченным',
        'mark_paid_confirm' => 'Будет записана оплата на остаток :amount.',
        'add' => 'Внести оплату',
        'refund' => 'Оформить возврат',
        'void' => 'Отменить запись',
        'done_payment' => 'Оплата записана',
        'done_refund' => 'Возврат записан',
        'done_void' => 'Запись отменена',
        'failed' => 'Операция не выполнена',
    ],

    'fields' => [
        'amount' => 'Сумма',
        'paid_at' => 'Дата и время',
        'method' => 'Способ',
        'method_other' => 'Другой способ',
        'comment' => 'Комментарий',
        'reason' => 'Причина отмены',
        'operation' => 'Запись',
        'author' => 'Кто',
        'state' => 'Состояние',
        'allow_overpayment' => 'Разрешить переплату',
        'notify' => 'Уведомить покупателя',
        'received' => 'Оплата получена',
        'status' => 'Статус оплаты',
        'paid_amount' => 'Оплачено',
        'paid_date' => 'Дата оплаты',
    ],

    'hints' => [
        'received_amount' => 'Пусто — вся сумма заказа.',
    ],

    'voided' => 'Отменена',

    'warning' => 'Заказ оплачен на :amount — оформите возврат.',
    'warning_bulk' => 'Среди выбранных есть оплаченные (всего :amount) — оформите возвраты.',

    'errors' => [
        'already_paid' => 'Заказ уже оплачен.',
        'not_required' => 'Оплата не требуется: сумма заказа равна нулю.',
        'closed_status' => 'У отменённого или истёкшего обращения можно только оформить возврат или отменить запись.',
        'not_for_inquiry' => 'У заявки нет отметки об оплате.',
        'amount_invalid' => 'Сумма должна быть больше нуля.',
        'over_remainder' => 'Сумма больше остатка к оплате (:remaining). Отметьте «Разрешить переплату».',
        'over_paid' => 'Нельзя вернуть больше оплаченного (:paid).',
        'comment_required' => 'Укажите комментарий к возврату.',
        'reason_required' => 'Укажите причину отмены.',
        'operation_missing' => 'Запись не найдена или уже отменена.',
        'void_refund_first' => 'Сначала отмените возврат: без этой оплаты возвратов было бы больше, чем оплат.',
        'date_future' => 'Дата не может быть в будущем.',
        'date_before_order' => 'Дата не может быть раньше создания заказа.',
    ],

    'mail' => [
        'paid_subject' => 'Оплата по заказу :number получена',
        'refund_subject' => 'Возврат по заказу :number',
        'paid_text' => 'Мы получили оплату по обращению :number на сумму :amount.',
        'refund_text' => 'По обращению :number оформлен возврат на сумму :amount.',
    ],

    'cabinet' => [
        'paid_title' => 'Оплата по обращению :number',
        'refund_title' => 'Возврат по обращению :number',
        'paid_body' => 'Получена оплата :amount. Оплачено :paid из :total. Это уведомление не является кассовым чеком.',
        'refund_body' => 'Оформлен возврат :amount. Оплачено :paid из :total. Это уведомление не является кассовым чеком.',
    ],
];
