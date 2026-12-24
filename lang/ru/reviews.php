<?php

declare(strict_types=1);

// Stage 27, TZ section 38 (RV). Tasks B and C add the texts of the storefront, the admin resource and the messages.
return [

    'title' => 'Отзывы',

    'status' => [
        'pending' => 'Ожидает проверки',
        'published' => 'Опубликован',
        'rejected' => 'Отклонён',
        'hidden' => 'Скрыт',
    ],

    'author_mode' => [
        'buyers' => 'Только купившие этот товар',
        'customers' => 'Любой покупатель с аккаунтом',
        'verified_contact' => 'Любой посетитель с подтверждённым email или телефоном',
    ],

    'publish_mode' => [
        'moderated' => 'После проверки менеджером',
        'instant' => 'Сразу',
    ],

    'request_consent' => [
        'opt_in' => 'Только тем, кто разрешил',
        'opt_out' => 'Всем, кто не отказался',
    ],

    'on_account_deletion' => [
        'delete' => 'Удалять вместе с аккаунтом',
        'anonymize' => 'Оставлять без имени и фото',
    ],

    'name_format' => [
        'initial' => 'Имя и первая буква фамилии',
        'first_name' => 'Только имя',
    ],

    'flags' => [
        'link' => 'Ссылка в тексте',
        'phone' => 'Телефон в тексте',
        'stop_word' => 'Стоп-слово',
        'caps' => 'Много заглавных букв',
        'repeats' => 'Повторы символов',
    ],

    'actions' => [
        'created' => 'Создан',
        'edited' => 'Изменён автором',
        'published' => 'Опубликован',
        'rejected' => 'Отклонён',
        'hidden' => 'Скрыт',
        'restored' => 'Возвращён',
        'replied' => 'Ответ магазина',
        'reply_removed' => 'Ответ удалён',
        'photo_removed' => 'Фото удалено',
    ],

    'settings' => [
        'title' => 'Отзывы',
        'tabs' => [
            'general' => 'Общее',
            'publishing' => 'Публикация',
            'photos' => 'Фото',
            'notifications' => 'Уведомления',
            'reminder' => 'Напоминание',
            'data' => 'Данные',
        ],
        'fields' => [
            'enabled' => 'Отзывы о товарах',
            'author_mode' => 'Кто может оставить отзыв',
            'require_phone_verified' => 'Требовать подтверждённый телефон у покупателя',
            'guest_phone_enabled' => 'Разрешить подтверждение телефоном',
            'show_rating_in_listings' => 'Показывать рейтинг в списках товаров',
            'json_ld_enabled' => 'Рейтинг в микроразметке',
            'json_ld_min_reviews' => 'Минимум отзывов для разметки',
            'photos_first' => 'Сначала отзывы с фото и текстом',
            'publish_mode' => 'Публикация',
            'photos_need_moderation' => 'Отзывы с фото — всегда на проверку',
            'text_required' => 'Текст обязателен',
            'edit_window_minutes' => 'Правка отзыва, минут',
            'stop_words' => 'Стоп-слова',
            'reject_reasons' => 'Причины отклонения',
            'photos_enabled' => 'Разрешить фото в отзывах',
            'notify_shop_mail' => 'Письмо магазину о новом отзыве',
            'notify_shop_telegram' => 'Сообщение в рабочий чат Telegram',
            'notify_only_pending' => 'Только отзывы, ожидающие проверки',
            'notify_author_published' => 'Автору: отзыв опубликован',
            'notify_author_rejected' => 'Автору: отзыв отклонён',
            'notify_author_reply' => 'Автору: магазин ответил',
            'requests_enabled' => 'Просить оценить покупку',
            'request_days' => 'Через сколько дней после выполнения',
            'request_mail' => 'Письмо',
            'request_telegram' => 'Telegram',
            'request_consent' => 'Кому напоминать',
            'author_name_format' => 'Имя автора',
            'on_account_deletion' => 'Отзывы при удалении аккаунта',
        ],
        'hints' => [
            'enabled' => 'Пока выключено, отзывов нет ни на витрине, ни в меню; данные не удаляются.',
            'guest_phone_enabled' => 'Каждое подтверждение телефона расходует баланс сервиса подтверждения.',
            'stop_words' => 'По одному слову в строке, не больше 200 строк.',
            'reject_reasons' => 'По одной причине в строке.',
            'edit_window_minutes' => '0 — правка запрещена, не больше 1440.',
        ],
        'errors' => [
            'stop_words_limit' => 'Не больше 200 стоп-слов.',
            'reject_reasons_required' => 'Нужна хотя бы одна причина.',
            'reject_reason_long' => 'Причина отклонения — не длиннее 190 знаков.',
        ],
    ],
];
