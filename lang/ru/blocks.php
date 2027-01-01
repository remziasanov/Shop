<?php

declare(strict_types=1);

/**
 * Stage 28: page blocks and the settings page «Блог и подборки» (TZ section 39).
 */
return [

    'enums' => [
        'blog_post_status' => [
            'draft' => 'Черновик',
            'published' => 'Опубликована',
        ],
        'collection_mode' => [
            'manual' => 'Вручную',
            'rules' => 'По правилам',
        ],
    ],

    'admin' => [
        'tab' => 'Блоки',
        'main_tab' => 'Основное',
        'blocks' => 'Блоки страницы',
        'blocks_top' => 'Блоки над товарами',
        'blocks_bottom' => 'Блоки под товарами',
        'category_hint' => 'Блоки выводятся только на первой странице категории без выбранных фильтров.',
        'feature_off' => 'не показывается: функция выключена',
        'image_alt' => 'Alt-текст изображения',
        'caption' => 'Подпись',
        'link' => 'Ссылка',
        'open_first' => 'Раскрыть первый вопрос',
        'json_ld' => 'Разметка для поисковиков',
        'question' => 'Вопрос',
        'answer' => 'Ответ',
        'questions' => 'Вопросы и ответы',
        'add_question' => 'Добавить вопрос',
        'rubric' => 'Рубрика',
        'all_rubrics' => 'Все рубрики',
        'count' => 'Количество карточек',
        'posts_all' => 'Ссылка «Все статьи»',
        'collections_mode' => 'Какие подборки',
        'collections_all' => 'Все из списка',
        'collections_selected' => 'Выбранные',
        'collections' => 'Подборки',
        'collections_link' => 'Ссылка «Все подборки»',
        'collection' => 'Подборка',
    ],

    'errors' => [
        'too_many' => 'В одном месте может быть не больше :max блоков.',
        'too_large' => 'Блоки занимают слишком много места (не больше :max КБ). Сократите тексты.',
    ],

    'storefront' => [
        'faq_title' => 'Вопросы и ответы',
        'posts_all' => 'Все статьи',
        'collections_all' => 'Все подборки',
        'products_count' => '{1} :count товар|[2,4] :count товара|[5,*] :count товаров',
    ],

    'settings' => [
        'title' => 'Блог и подборки',
        'tabs' => [
            'blog' => 'Блог',
            'collections' => 'Подборки',
            'blocks' => 'Блоки',
        ],
        'fields' => [
            'blog_enabled' => 'Блог',
            'blog_title' => 'Название раздела',
            'blog_intro' => 'Вводный текст',
            'blog_per_page' => 'Статей на странице',
            'blog_show_date' => 'Показывать дату',
            'blog_show_author' => 'Показывать автора',
            'blog_default_author' => 'Автор по умолчанию',
            'blog_related_count' => '«Читайте также»: статей (0 — не показывать)',
            'blog_rss_enabled' => 'RSS-лента',
            'blog_rss_count' => 'Статей в RSS',
            'blog_rss_full_text' => 'Полный текст в RSS',
            'blog_meta_title' => 'Заголовок для поиска',
            'blog_meta_description' => 'Описание для поиска',
            'blog_in_llms' => 'Показывать блог в llms.txt',
            'collections_enabled' => 'Подборки',
            'collections_title' => 'Название списка',
            'collections_index_enabled' => 'Страница списка подборок',
            'collections_index_min_products' => 'Минимум товаров для индексации',
            'collections_meta_title' => 'Заголовок списка для поиска',
            'collections_meta_description' => 'Описание списка для поиска',
            'collections_in_llms' => 'Показывать подборки в llms.txt',
            'faq_json_ld' => 'Разметка вопросов и ответов',
        ],
        'hints' => [
            'blog_enabled' => 'Раздел появляется на сайте с первой опубликованной статьёй.',
            'collections_enabled' => 'Подборка появляется на сайте после включения; пункт меню добавляется вручную.',
            'faq_json_ld' => 'Действует для блоков «Вопросы и ответы» на индексируемых страницах.',
            'blog_rss_enabled' => 'Лента статей для программ-читалок. Действует, когда включён блог.',
            'collections_index_enabled' => 'Отдельная страница со всеми подборками. Действует, когда включены подборки.',
        ],
    ],

];
