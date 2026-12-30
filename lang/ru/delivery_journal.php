<?php

declare(strict_types=1);

// DL-14: the journal of requests to delivery services.
return [
    'singular' => 'Обращение к службе',
    'plural' => 'Журнал обращений к службам доставки',
    'fields' => [
        'created_at' => 'Когда',
        'carrier' => 'Служба',
        'operation' => 'Операция',
        'outcome' => 'Исход',
        'failure' => 'Вид сбоя',
        'status' => 'HTTP',
        'duration' => 'Мс',
        'unknown_codes' => 'Неизвестные статусы',
        'order' => 'Заказ',
        'shipment' => 'ID отправления',
    ],
    'operation' => [
        'check' => 'Проверка', 'token' => 'Получение токена', 'quote' => 'Расчёт', 'points' => 'Пункты выдачи', 'create' => 'Создание', 'info' => 'Сведения',
        'label' => 'Этикетка', 'cancel' => 'Отмена', 'track' => 'Трекинг', 'hint' => 'Подсказка адреса',
    ],
    'outcome' => ['ok' => 'Успех', 'refusal' => 'Отказ службы', 'failure' => 'Сбой', 'limited' => 'Лимит запросов', 'breaker' => 'Приостановлена'],
    'failure' => ['network' => 'Сеть', 'timeout' => 'Таймаут', 'server_error' => 'Ошибка службы', 'auth' => 'Авторизация', 'limit' => 'Лимит', 'parse' => 'Не разобран ответ', 'size' => 'Слишком большой ответ'],
];
