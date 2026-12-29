<?php

declare(strict_types=1);

return [
    'statuses' => [
        'uploaded' => 'Загружен',
        'analyzing' => 'Проверка файла',
        'analyzed' => 'Проверен',
        'awaiting_decision' => 'Ждёт решения',
        'queued' => 'В очереди',
        'processing' => 'Обработка',
        'completed' => 'Завершён',
        'completed_with_errors' => 'Завершён с ошибками',
        'failed' => 'Сбой',
        'cancelled' => 'Отменён',
    ],

    'modes' => [
        'create_update' => 'Создать и обновить',
        'prices_stock' => 'Только обновить цены и остатки',
        'full_sync' => 'Полная синхронизация',
    ],

    'empty_cell' => [
        'keep' => 'Не менять',
        'clear' => 'Очистить',
    ],

    'photo_mode' => [
        'replace' => 'Заменить, если в ячейке есть фото',
        'append' => 'Добавить к существующим',
        'skip' => 'Не трогать',
    ],

    'media_source' => [
        'none' => 'Без архива фото',
        'zip' => 'ZIP-архив',
        'server_dir' => 'Папка на сервере',
    ],

    'issue_level' => [
        'error' => 'Ошибка',
        'warning' => 'Предупреждение',
    ],

    'export_types' => [
        'catalog' => 'Каталог',
        'orders' => 'Обращения',
        'promo_batch' => 'Коды партии',
        'customer_orders_xlsx' => 'История заказов покупателя (Excel)',
        'customer_orders_pdf' => 'История заказов покупателя (PDF)',
        'price_list' => 'Прайс-лист группы',
        'sales_report' => 'Отчёт продаж',
        'reviews' => 'Отзывы',
        'stock_movements' => 'Движение остатков',
        'stocktake' => 'Инвентаризация',
        'returns' => 'Возвраты',
        'segment_customers' => 'Покупатели сегмента',
        'loyalty_transactions' => 'Операции с баллами',
        'certificates' => 'Сертификаты',
        'certificate_batch_pdf' => 'Сертификаты партии (PDF с кодами)',
        'certificate_batch_xlsx' => 'Сертификаты партии (таблица с кодами)',
        'orders_commerceml' => 'Заказы (CommerceML)',
        'contract_price_list' => 'Прайс-лист по договору',
    ],

    'export_statuses' => [
        'queued' => 'В очереди',
        'processing' => 'Формируется',
        'completed' => 'Готов',
        'failed' => 'Сбой',
    ],

    'category_separators' => [
        '/' => '/ (косая черта)',
        '>' => '> (стрелка)',
        '|' => '| (вертикальная черта)',
    ],

    'fields' => [
        'composition' => 'Состав комплекта',
        'bundle_discount' => 'Скидка комплекта',
        'sku' => 'Артикул',
        'name' => 'Название',
        'category' => 'Категория',
        'price' => 'Цена',
        'cost_price' => 'Закупочная цена',
        'old_price' => 'Старая цена',
        'stock' => 'Остаток',
        'unit' => 'Единица',
        'brand' => 'Бренд',
        'short_description' => 'Краткое описание',
        'description' => 'Описание',
        'photos' => 'Фото',
        'active' => 'Активен',
        'featured' => 'Хит',
        'new' => 'Новинка',
        'sales_mode' => 'Режим продажи',
        'price_on_request' => 'Цена по запросу',
        'sort' => 'Порядок',
        'meta_title' => 'Meta title',
        'meta_description' => 'Meta description',
        'age' => 'Возраст',
        'parent_sku' => 'Артикул карточки',
        'barcode' => 'Штрихкод',
        'low_stock' => 'Порог остатка',
        'weight' => 'Вес',
        'length' => 'Длина',
        'width' => 'Ширина',
        'height' => 'Высота',
        'dimensions' => 'Габариты',
    ],

    'category_fields' => [
        'path' => 'Путь',
        'description' => 'Описание',
        'sort' => 'Порядок',
        'active' => 'Активна',
        'sales_mode' => 'Режим продажи',
        'photo' => 'Фото',
        'meta_title' => 'Meta title',
        'meta_description' => 'Meta description',
        'age' => 'Возраст',
    ],

    'mapping' => [
        'ignored' => 'Не импортировать',
        'attribute' => 'Характеристика: :name',
        'duplicate' => 'Колонка «:header» пропущена: поле «:field» уже назначено колонке «:first».',
    ],

    'errors' => [
        'composition' => 'Состав комплекта — от 1 до :max артикулов через точку с запятой.',
        'composition_unknown' => 'В составе комплекта не найден артикул «:sku».',
        'composition_variant' => 'У модификации не может быть состава комплекта.',
        'bundle_discount' => 'Скидка комплекта — «10%» или сумма в рублях.',
        'file_unreadable' => 'Не удалось прочитать файл. Загрузите файл .xlsx или .csv.',
        'xls_unsupported' => 'Старый формат .xls не поддерживается. Сохраните файл как .xlsx или .csv.',
        'sheet_not_found' => 'В файле нет листа «:sheet».',
        'empty_file' => 'В файле нет данных: первая строка должна содержать заголовки.',
        'no_sku_column' => 'Не найдена колонка с артикулом. Назначьте колонку «Артикул».',
        'analysis_failed' => 'Не удалось проверить файл.',

        'required' => 'Поле «:field» обязательно.',
        'required_new' => 'Для нового товара обязательно поле «:field».',
        'too_long' => 'Поле «:field» длиннее :max символов.',
        'invalid_price' => 'Цена должна быть числом не меньше 0, например «1 290,50».',
        'price_too_big' => 'Слишком большая цена.',
        'invalid_stock' => 'Остаток должен быть целым числом не меньше 0.',
        'invalid_integer' => 'Значение должно быть целым числом.',
        'invalid_bool' => 'Допустимые значения: да / нет / 1 / 0 / true / false / + / −.',
        'invalid_age' => 'Допустимые значения: 16, 18, пусто (наследовать) или 0 (очистить).',
        'invalid_sales_mode' => 'Допустимые значения: корзина, резерв, корзина и резерв, заявка, витрина, по умолчанию.',
        'duplicate_sku' => 'Артикул повторяется в файле (первая строка: :row).',
        'category_too_deep' => 'Путь категории глубже :max уровней.',
        'photo_too_long' => 'Ссылка или имя файла фото длиннее :max символов.',
    ],

    'warnings' => [
        'bundle_discount_ordinary' => 'Скидка комплекта пропущена: это обычный товар, а не комплект.',
        'bundle_discount_ignored' => 'Скидка комплекта пропущена: у нового артикула не заполнен «Состав комплекта», будет создан обычный товар.',
        'bundle_stock' => 'Остаток комплекта не загружается: он считается по составу.',
        'nothing_to_update' => 'В строке нет цены и остатка для обновления.',
        'old_price_not_greater' => 'Старая цена не больше текущей — зачёркнутая цена показана не будет.',
        'attribute_empty_name' => 'Характеристика без названия пропущена.',
    ],
];
