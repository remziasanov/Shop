<?php

declare(strict_types=1);

return [
    'operation' => [
        'accrual' => 'Начисление за заказ', 'spend' => 'Списание в заказ', 'restore' => 'Возврат списанных', 'revoke' => 'Отмена начисленных',
        'expire' => 'Сгорание', 'adjust' => 'Корректировка', 'referral_referrer' => 'Бонус за друга', 'referral_friend' => 'Бонус по приглашению', 'forfeit' => 'Обнуление',
    ],
    'referral_status' => ['registered' => 'Зарегистрировался', 'review' => 'На проверке', 'qualified' => 'Бонусы ожидают', 'rewarded' => 'Бонусы доступны', 'rejected' => 'Отклонено'],
    'referral_reject' => [
        'self' => 'Приглашение себя', 'phone_reused' => 'Номер уже использован', 'existing_customer' => 'Уже был покупателем', 'blocked' => 'Покупатель заблокирован',
        'expired' => 'Срок вышел', 'limit' => 'Достигнут предел', 'returned' => 'Возврат', 'manual' => 'Отклонено сотрудником',
    ],
    'referral_suspicious' => ['review' => 'На проверку сотруднику', 'reject' => 'Отклонять', 'ignore' => 'Не проверять'],

    'settings' => [
        'points_tab' => 'Баллы',
        'referral_tab' => 'Приведи друга',
        'points_locked' => 'Бонусные баллы появятся в следующих обновлениях и пока выключены.',
        'referral_locked' => '«Приведи друга» появится в следующих обновлениях и пока выключено.',
    ],
];
