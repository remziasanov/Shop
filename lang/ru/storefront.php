<?php

declare(strict_types=1);

return [

    'skip_to_content' => 'Перейти к содержимому',

    'header' => [
        'home' => 'На главную',
        'menu' => 'Открыть меню',
        'menu_close' => 'Закрыть меню',
        'search_label' => 'Поиск по магазину',
        'search_placeholder' => 'Поиск товаров',
        'search_submit' => 'Найти',
        'search_suggestions' => 'Подсказки поиска',
        'search_all_results' => 'Все результаты',
        'cart' => 'Корзина',
        'phone' => 'Позвонить',
        'categories' => 'Категории товаров',
        'subcategories' => 'Подкатегории',
    ],

    'bottom_bar' => [
        'label' => 'Быстрая навигация',
        'catalog' => 'Каталог',
        'search' => 'Поиск',
        'cart' => 'Корзина',
    ],

    'footer' => [
        'contacts' => 'Контакты',
        'working_hours' => 'Режим работы',
        'menu' => 'Меню подвала',
        'requisites' => 'Реквизиты продавца',
        'socials' => 'Мы в соцсетях',
        'legal' => 'Правовая информация',
        'copyright' => '© :year :name',
    ],

    'home' => [
        'title' => 'Главная',
        'welcome' => 'Добро пожаловать в :name',
    ],

    'breadcrumbs' => [
        'label' => 'Навигационная цепочка',
        'home' => 'Главная',
        'catalog' => 'Каталог',
    ],

    'catalog' => [
        'title' => 'Каталог',
        'categories' => 'Категории',
        'products' => 'Товары',
        'products_count' => ':count товар|:count товара|:count товаров',
        'empty' => 'Товаров не найдено. Попробуйте изменить фильтры.',
        'reset' => 'Сбросить фильтры',
        'page' => 'Страница :page',
    ],

    'sort' => [
        'label' => 'Сортировка',
        'default' => 'По умолчанию',
        'price_asc' => 'Сначала дешевле',
        'price_desc' => 'Сначала дороже',
        'name' => 'По названию',
        'new' => 'Новинки',
    ],

    'filters' => [
        'title' => 'Фильтры',
        'show' => 'Фильтры и сортировка',
        'price' => 'Цена, ₽',
        'price_from' => 'От',
        'price_to' => 'До',
        'in_stock' => 'Только в наличии',
        'brands' => 'Бренд',
        'labels' => 'Метки',
        'apply' => 'Применить',
        'reset' => 'Сбросить',
        // Characteristic filters (FL-13).
        'open' => 'Фильтры (:count)',
        'close' => 'Закрыть фильтры',
        'show_products' => 'Показать :count товар|Показать :count товара|Показать :count товаров',
        'reset_all' => 'Сбросить всё',
        'active' => 'Выбранные фильтры',
        'remove' => 'Убрать фильтр: :filter',
        'from' => ':name, от',
        'to' => ':name, до',
        'range_between' => 'от :min до :max',
        'range_from' => 'от :value',
        'range_to' => 'до :value',
    ],

    'labels' => [
        'hit' => 'Хит',
        'new' => 'Новинка',
        'sale' => 'Скидка',
    ],

    'availability' => [
        'in' => 'В наличии',
        'out' => 'Нет в наличии',
        'low' => 'Мало',
        'exact' => 'В наличии: :qty :unit',
    ],

    'actions' => [
        'cart' => 'В корзину',
        'reservation' => 'Зарезервировать',
        'reservation_single' => 'Зарезервировать только этот товар',
        'reserve_to_cart' => 'В резерв',
        'inquiry' => 'Оставить заявку',
    ],

    'product' => [
        'showcase_call' => 'Заказ по телефону:',
        'sku' => 'Артикул',
        'brand' => 'Бренд',
        'unit' => 'Единица',
        'per_unit' => 'за :unit',
        'price_on_request' => 'Цена по запросу',
        'discount' => '−:percent%',
        'tab_description' => 'Описание',
        'tab_specs' => 'Характеристики',
        'no_description' => 'Описание отсутствует.',
        'no_specs' => 'Характеристики не указаны.',
        'similar' => 'Похожие товары',
        'no_photo' => 'Нет фото',
    ],

    'gallery' => [
        'label' => 'Фотографии товара',
        'prev' => 'Предыдущее фото',
        'next' => 'Следующее фото',
        'thumb' => 'Показать фото :n',
        'fullscreen' => 'Открыть на весь экран',
        'close' => 'Закрыть',
        'counter' => 'Фото :current из :total',
    ],

    'search' => [
        'title' => 'Поиск',
        'results_for' => 'Результаты по запросу «:term»',
        'empty_query' => 'Введите запрос, чтобы найти товары по названию или артикулу.',
        'nothing_found' => 'По запросу «:term» ничего не найдено. Проверьте написание или попробуйте другой запрос.',
        'corrected' => 'Показаны результаты по запросу «:term».',
        'search_exact' => 'Искать «:term»',
    ],

    'pagination' => [
        'label' => 'Постраничная навигация',
        'prev' => 'Назад',
        'next' => 'Вперёд',
        'page' => 'Страница :page',
    ],

];
